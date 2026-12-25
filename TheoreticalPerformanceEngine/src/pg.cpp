#include "core.hpp"
#include <libpq-fe.h>

namespace tpe {
namespace {
using DB=std::unique_ptr<PGconn,decltype(&PQfinish)>;
using Rows=std::unique_ptr<PGresult,decltype(&PQclear)>;
class Session final: public AsyncPg {
    Rows result{nullptr,PQclear};
    bool output=false,duplicate=false;
    void flush(){
        int v=PQflush(db.get());
        if(v<0)throw unavailable();
        output=v>0;
    }
    void check(const Rows& r){
        if(!r||PQstatus(db.get())!=CONNECTION_OK||PQtransactionStatus(db.get())!=PQTRANS_IDLE){
            db.reset();throw unavailable();
        }
        if(PQresultStatus(r.get())!=PGRES_TUPLES_OK){
            auto code=PQresultErrorField(r.get(),PG_DIAG_SQLSTATE);
            string state=code?code:"08006";
            bool transient=state.starts_with("08")||state.starts_with("53")||
                state.starts_with("40")||state.starts_with("57")||state=="55P03";
            throw unavailable(transient?503:500);
        }
    }
    DB db{nullptr,PQfinish};
    std::unique_ptr<FILE,decltype(&fclose)> protocol{nullptr,fclose};
    string control=env("CONTROL");
    void prepare(const char* name, const char* text) {
        Rows r(PQprepare(db.get(),name,text,0,nullptr),PQclear);
        if(!r||PQresultStatus(r.get())!=PGRES_COMMAND_OK)
            throw std::runtime_error("prepare failed: "+string(PQerrorMessage(db.get())));
    }
    void open(){
        db.reset(PQconnectdb(env("TPE_PG").c_str()));
        if(!db||PQstatus(db.get())!=CONNECTION_OK){db.reset();throw unavailable();}
        if(const char* path=std::getenv("TPE_TRACE_SQL")){
            protocol.reset(fopen(path,"a"));
            if(!protocol)throw std::runtime_error("protocol output");
            PQtrace(db.get(),protocol.get());
        }
        try {
            prepare("post","SELECT * FROM tpe.post($1,$2,$3,$4)");
            if(control=="select")prepare("test","SELECT 1");
            if(control=="write")prepare("test","UPDATE tpe.probe SET n=n+1 WHERE id=1 RETURNING n");
            for(int detail:{0,1}){
                string text=R"(SELECT c.balance_cents,i.id,i.total_cents,i.number,
                    to_char(i.issued_at AT TIME ZONE 'UTC','YYYY-MM-DD"T"HH24:MI:SS.US"Z"'),
                    i.paid_at IS NOT NULL,)";
                text+=detail?R"(coalesce((select string_agg(o.id::text,',' order by o.id) from orders o
                              where o.invoice_id=i.id and o.client_id=i.client_id),'') )":"'' ";
                text+=R"(FROM clients c LEFT JOIN LATERAL
                    (SELECT * FROM invoices WHERE client_id=c.id AND
                    ($2::timestamptz IS NULL OR (issued_at,id)<($2,$3::bigint))
                    ORDER BY issued_at DESC,id DESC LIMIT $4::int) i ON true
                    WHERE c.id=$1 ORDER BY i.issued_at DESC,i.id DESC)";
                prepare(detail?"detail":"brief",text.c_str());
            }
        } catch(...){db.reset();throw;}
    }
    Rows query(const char* name,int n,const char** args){
        // The blocking libpq API consumes the entire extended query cycle.
        Rows r(PQexecPrepared(db.get(),name,n,args,nullptr,nullptr,0),PQclear);
        check(r);
        return r;
    }
public:
    Session(){open();}
    ~Session()override{if(db&&protocol)PQuntrace(db.get());}
    void submit(const Request& q)override{
        if(!db)open();
        result.reset();duplicate=false;
        if(PQsetnonblocking(db.get(),1))throw unavailable();
        string client=std::to_string(q.client);
        int ok;
        if(q.op!="get"){
            string amount=std::to_string(q.cents);
            const char* p[]={client.c_str(),q.op.c_str(),amount.c_str(),q.key.empty()?nullptr:q.key.c_str()};
            ok=PQsendQueryPrepared(db.get(),"post",4,p,nullptr,nullptr,0);
        }else{
            string last=std::to_string(q.last),limit=std::to_string(q.limit+1);
            const char* p[]={client.c_str(),q.before.empty()?nullptr:q.before.c_str(),last.c_str(),limit.c_str()};
            ok=PQsendQueryPrepared(db.get(),q.orders?"detail":"brief",4,p,nullptr,nullptr,0);
        }
        if(!ok)throw unavailable();
        flush();
    }
    int socket()const override{return PQsocket(db.get());}
    bool flushing()const override{return output;}
    std::optional<Response> complete(const Request& q)override{
        if(output)flush();
        if(!PQconsumeInput(db.get()))throw unavailable();
        while(!PQisBusy(db.get())){
            Rows next(PQgetResult(db.get()),PQclear);
            if(!next){
                check(result);
                if(duplicate||output)throw unavailable();
                return unpack(q,std::move(result));
            }
            if(result)duplicate=true;
            result=std::move(next);
        }
        return std::nullopt;
    }
    Response run(const Request& q) override{
        if(!db)open();
        if(!control.empty()){
            auto r=query("test",0,nullptr);
            return {200,PQgetvalue(r.get(),0,0)};
        }
        string client=std::to_string(q.client);
        if(q.op!="get"){
            string amount=std::to_string(q.cents);
            const char* p[]={client.c_str(),q.op.c_str(),amount.c_str(),q.key.empty()?nullptr:q.key.c_str()};
            auto r=query("post",4,p);
            return unpack(q,std::move(r));
        }
        string last=std::to_string(q.last),limit=std::to_string(q.limit+1);
        const char* p[]={client.c_str(),q.before.empty()?nullptr:q.before.c_str(),last.c_str(),limit.c_str()};
        auto r=query(q.orders?"detail":"brief",4,p);
        return unpack(q,std::move(r));
    }
    Response unpack(const Request& q,Rows r){
        if(q.op!="get"){
            if(PQntuples(r.get())!=1)throw unavailable();
            return {atoi(PQgetvalue(r.get(),0,0)),PQgetvalue(r.get(),0,1)};
        }
        if(!PQntuples(r.get()))return missing();
        std::vector<Invoice> items;
        for(int i=0;i<PQntuples(r.get())&&!PQgetisnull(r.get(),i,1);++i){
            auto v=[&](int k){return PQgetvalue(r.get(),i,k);};
            items.push_back({atoll(v(1)),atoll(v(2)),v(3),v(4),v(6),*v(5)=='t'});
        }
        return page(q,atoll(PQgetvalue(r.get(),0,0)),items);
    }
};
}
std::unique_ptr<AsyncPg> session(){return std::make_unique<Session>();}
std::unique_ptr<Engine> pg(){return std::make_unique<Session>();}
}
