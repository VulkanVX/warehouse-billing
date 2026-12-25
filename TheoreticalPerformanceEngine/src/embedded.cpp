#include "core.hpp"
#include <sqlite3.h>
#include <map>
#include <thread>

namespace tpe {
namespace {
using std::to_string;
struct Stmt {
    sqlite3_stmt* s;
    explicit Stmt(sqlite3_stmt* stmt):s(stmt){}
    Stmt(const Stmt&)=delete;
    ~Stmt(){sqlite3_reset(s);sqlite3_clear_bindings(s);}
    Stmt& bind(int i,Id x){if(sqlite3_bind_int64(s,i,x))throw unavailable();return *this;}
    Stmt& bind(int i,const string& x){
        if(sqlite3_bind_text(s,i,x.data(),x.size(),SQLITE_TRANSIENT))throw unavailable();
        return *this;
    }
    bool row(){
        int rc=sqlite3_step(s);
        if(rc==SQLITE_ROW)return true;
        if(rc!=SQLITE_DONE)throw std::runtime_error(sqlite3_errmsg(sqlite3_db_handle(s)));
        return false;
    }
    void apply(){
        if(row()||sqlite3_changes(sqlite3_db_handle(s))!=1)throw std::runtime_error("row count");
    }
    Id num(int i){return sqlite3_column_int64(s,i);}
    string text(int i){auto p=sqlite3_column_text(s,i);return p?(const char*)p:"";}
};

class Owner final:public Engine {
    std::unique_ptr<sqlite3,decltype(&sqlite3_close_v2)> db{nullptr,sqlite3_close_v2};
    std::map<string_view,sqlite3_stmt*> statements;
    Id waited=0;
    static int busy(void* data,int attempts){
        auto& self=*static_cast<Owner*>(data);
        if(!attempts)self.waited=now();
        if(now()-self.waited>=4000000000LL)return 0;
        std::this_thread::sleep_for(std::chrono::microseconds(50));
        return 1;
    }
    void exec(const char* sql){
        if(sqlite3_exec(db.get(),sql,nullptr,nullptr,nullptr)!=SQLITE_OK)
            throw std::runtime_error(sqlite3_errmsg(db.get()));
    }
    // Only literal SQL is used as the cache key.
    Stmt stmt(const char* sql){
        auto& handle=statements[sql];
        if(!handle&&sqlite3_prepare_v3(db.get(),sql,-1,SQLITE_PREPARE_PERSISTENT,&handle,nullptr))
            throw std::runtime_error(sqlite3_errmsg(db.get()));
        return Stmt(handle);
    }
    Response history(const Request& q,Id balance){
        auto rows=stmt("SELECT id,total_cents,number,issued_at,paid_at IS NOT NULL FROM invoices "
            "WHERE client_id=? AND (issued_at,id)<(?,?) ORDER BY issued_at DESC,id DESC LIMIT ?");
        rows.bind(1,q.client).bind(2,q.before.empty()?"~":q.before).bind(3,q.last).bind(4,q.limit+1);
        std::vector<Invoice> items;
        while(rows.row()){
            string orders;
            if(q.orders&&int(items.size())<q.limit){
                auto ids=stmt("SELECT id FROM orders WHERE invoice_id=? ORDER BY id");
                ids.bind(1,rows.num(0));
                while(ids.row()){if(!orders.empty())orders+=',';orders+=to_string(ids.num(0));}
            }
            items.push_back({rows.num(0),rows.num(1),rows.text(2),rows.text(3),std::move(orders),rows.num(4)!=0});
        }
        return page(q,balance,items);
    }
    Response post(const Request& q,Id b){
        bool charge=q.op=="charge";
        if(charge&&q.cents>b)return decline(b,q.cents);
        if(!charge&&q.cents>LLONG_MAX-b)return issue(409,"balance_limit","Top-up would exceed the balance limit");
        Id delta=charge?-q.cents:q.cents;
        b+=delta;
        stmt("INSERT INTO wallet_entries(client_id,kind,delta_cents,balance_after_cents) VALUES(?,?,?,?)")
            .bind(1,q.client).bind(2,q.op).bind(3,delta).bind(4,b).apply();
        string paid;
        while(!charge&&b>0){
            Id id,cost;
            {
                auto i=stmt("SELECT id,total_cents FROM invoices WHERE client_id=? AND paid_at IS NULL ORDER BY issued_at,id LIMIT 1");
                if(!i.bind(1,q.client).row()||i.num(1)>b)break;
                id=i.num(0);cost=i.num(1);
            }
            b-=cost;
            stmt("INSERT INTO wallet_entries(client_id,kind,delta_cents,balance_after_cents,invoice_id) VALUES(?,'settlement',?,?,?)")
                .bind(1,q.client).bind(2,-cost).bind(3,b).bind(4,id).apply();
            stmt("UPDATE invoices SET paid_at=strftime('%Y-%m-%dT%H:%M:%f000Z','now') WHERE id=? AND paid_at IS NULL").bind(1,id).apply();
            if(!paid.empty())paid+=',';
            paid+=to_string(id);
        }
        stmt("UPDATE clients SET balance_cents=? WHERE id=?").bind(1,b).bind(2,q.client).apply();
        return success(q,b,charge?"":",\"settled_invoice_ids\":["+paid+"]");
    }
public:
    Owner(){
        sqlite3* ptr=nullptr;
        int rc=sqlite3_open_v2(env("TPE_FILE").c_str(),&ptr,SQLITE_OPEN_READWRITE|SQLITE_OPEN_NOMUTEX,nullptr);
        db.reset(ptr);
        if(rc)throw std::runtime_error("missing embedded database");
        if(env("SHORT_BUSY")=="1")sqlite3_busy_handler(ptr,busy,this);
        else sqlite3_busy_timeout(ptr,4000);
        exec("PRAGMA foreign_keys=ON;PRAGMA synchronous=FULL;PRAGMA wal_autocheckpoint=1000");
        int cache=std::clamp(atoi(env("CACHE_KIB","16384").c_str()),64,1048576);
        exec(("PRAGMA cache_size=-"+to_string(cache)).c_str());
        auto m=stmt("PRAGMA journal_mode");
        if(!m.row()||m.text(0)!="wal")throw std::runtime_error("WAL required");
    }
    ~Owner(){for(auto& [key,s]:statements)sqlite3_finalize(s);}
    void begin() override{exec("BEGIN IMMEDIATE");}
    void finish() override{exec("COMMIT");}
    void undo() override{if(!sqlite3_get_autocommit(db.get()))exec("ROLLBACK");}
    Response run(const Request& q)override{
        Id balance;
        {
            auto s=stmt("SELECT balance_cents FROM clients WHERE id=?");
            if(!s.bind(1,q.client).row())return missing();
            balance=s.num(0);
        }
        if(q.op=="get")return history(q,balance);
        if(!q.key.empty()){
            auto s=stmt("SELECT operation,amount_cents,status,response_body FROM request_receipts WHERE client_id=? AND key=?");
            if(s.bind(1,q.client).bind(2,q.key).row()){
                if(q.op!=s.text(0)||q.cents!=s.num(1))return conflict();
                return {int(s.num(2)),s.text(3)};
            }
        }
        auto r=post(q,balance);
        if(!q.key.empty())
            stmt("INSERT INTO request_receipts(client_id,key,operation,amount_cents,status,response_body) VALUES(?,?,?,?,?,?)")
                .bind(1,q.client).bind(2,q.key).bind(3,q.op).bind(4,q.cents).bind(5,r.status).bind(6,r.body).apply();
        return r;
    }
};
}
std::unique_ptr<Engine> embedded(){return std::make_unique<Owner>();}
}
