#include "core.hpp"
#include <curl/curl.h>
#include <atomic>
#include <barrier>
#include <fstream>
#include <thread>
#include <mutex>
#include <array>
#include <cstring>
#include <unistd.h>

namespace {
using namespace tpe;
using std::to_string;
struct Record {
    Id i=0,client=0,due=0,send=0,first=0,end=0,connected=0;
    int status=0,rc=0,worker=0;
    string kind,key,response,trace;
};
size_t save(char* data,size_t n,size_t m,void* arg){
    auto r=static_cast<Record*>(arg);r->response.append(data,n*m);return n*m;
}
size_t header(char* data,size_t n,size_t m,void* arg){
    auto r=static_cast<Record*>(arg);
    string_view line(data,n*m);
    if(line.starts_with("X-TPE-Ns: "))r->trace=string(line.substr(10,line.size()-12));
    return n*m;
}
void wait(Id t){
    timespec ts{t/1000000000,t%1000000000};
    while(clock_nanosleep(CLOCK_MONOTONIC,TIMER_ABSTIME,&ts,nullptr)==EINTR){}
}
struct Handle {
    CURL* h=curl_easy_init();
    string url;
    bool close;
    explicit Handle(string endpoint):url(std::move(endpoint)),close(env("CLOSE")=="1"){
        if(!h)throw std::runtime_error("curl init");
        curl_easy_setopt(h,CURLOPT_HTTP_VERSION,CURL_HTTP_VERSION_1_1);
        curl_easy_setopt(h,CURLOPT_WRITEFUNCTION,save);
        curl_easy_setopt(h,CURLOPT_HEADERFUNCTION,header);
        curl_easy_setopt(h,CURLOPT_PROXY,"");
        if(const auto* local=std::getenv("TPE_HTTP_SOCKET");local&&*local)
            curl_easy_setopt(h,CURLOPT_UNIX_SOCKET_PATH,local);
        curl_easy_setopt(h,CURLOPT_NOSIGNAL,1L);
        curl_easy_setopt(h,CURLOPT_TIMEOUT_MS,9000L);
        curl_easy_setopt(h,CURLOPT_FRESH_CONNECT,long(close));
        curl_easy_setopt(h,CURLOPT_FORBID_REUSE,long(close));
    }
    ~Handle(){curl_easy_cleanup(h);}
    void perform(Record& r,const Request& q){
        string path=url+"/clients/"+to_string(q.client);
        auto* headers=curl_slist_append(nullptr,"Content-Type: application/json");
        if(q.op=="get"){
            path+="?limit=1&include_orders=0";
            curl_easy_setopt(h,CURLOPT_HTTPGET,1L);
        }else{
            path+="/"+q.op;
            headers=curl_slist_append(headers,("Idempotency-Key: "+q.key).c_str());
            curl_easy_setopt(h,CURLOPT_POSTFIELDS,q.cents==1?R"({"amount":"0.01"})":R"({"amount":"92233720368547758.07"})");
        }
        if(close)headers=curl_slist_append(headers,"Connection: close");
        curl_easy_setopt(h,CURLOPT_HTTPHEADER,headers);
        curl_easy_setopt(h,CURLOPT_URL,path.c_str());
        curl_easy_setopt(h,CURLOPT_WRITEDATA,&r);
        curl_easy_setopt(h,CURLOPT_HEADERDATA,&r);
        r.send=now();
        r.rc=curl_easy_perform(h);
        r.end=now();
        long code=0,fresh=0;curl_off_t t=0;
        curl_easy_getinfo(h,CURLINFO_RESPONSE_CODE,&code);
        curl_easy_getinfo(h,CURLINFO_STARTTRANSFER_TIME_T,&t);
        curl_easy_getinfo(h,CURLINFO_NUM_CONNECTS,&fresh);
        r.status=code;r.first=t?r.send+t*1000:0;r.connected=fresh;
        curl_slist_free_all(headers);
    }
};
}
int main(int argc,char** argv){
    using namespace tpe;
    if(argc!=8){
        std::cerr<<"probe URL|D|E|CPU N streams rate clients prefix output\n";return 2;
    }
    string endpoint=argv[1],prefix=argv[6];
    Id n=atoll(argv[2]),rate=atoll(argv[4]),clients=atoll(argv[5]);
    int streams=atoi(argv[3]);
    if(n<=0||rate<0||streams<1||clients<1||streams>256||n>50000000)return 2;
    string scenario=env("SCENARIO","uniform"),stop=env("STOP_FILE");
    const int warm=atoi(env("WARM","8").c_str());
    const unsigned seed=atoi(env("SEED","8731").c_str());
    const bool direct=endpoint=="D"||endpoint=="E",cpu=endpoint=="CPU";
    if(endpoint=="E"&&streams!=1)return 2;
    curl_global_init(CURL_GLOBAL_DEFAULT);
    std::ofstream out(argv[7]);
    if(!out)return 2;
    out<<"index\tstream\tclient\tkind\tkey\tdue\tsend\tfirst\tend\tstatus\terror\tconnect\ttrace\tbody\n";
    std::mutex guard;
    std::atomic<Id> index=0;
    Id origin=0;
    std::barrier gate(streams,[&]()noexcept{origin=now()+20'000'000;});
    std::vector<std::thread> threads;
    for(int w=0;w<streams;++w)threads.emplace_back([&,w]{
        std::vector<Record> logs;logs.reserve(1024);
        auto flush=[&]{
            std::lock_guard lock(guard);
            for(const auto& r:logs)out<<r.i<<'\t'<<r.worker<<'\t'<<r.client<<'\t'<<r.kind<<'\t'<<r.key<<'\t'
                <<r.due<<'\t'<<r.send<<'\t'<<r.first<<'\t'<<r.end<<'\t'<<r.status<<'\t'<<r.rc<<'\t'
                <<r.connected<<'\t'<<r.trace<<'\t'<<r.response<<'\n';
            out.flush();logs.clear();
        };
        auto t0=now();
        auto engine=direct?create(endpoint):nullptr;
        Handle h(endpoint);
        Id memory=1000000000;
        for(Id j=-warm;;++j){
            if(j==0){flush();gate.arrive_and_wait();wait(origin);}
            Id i=j<0?j*streams+w:index.fetch_add(1);
            if(i>=n)break;
            if(i>=0&&!stop.empty()&&access(stop.c_str(),F_OK)==0)break;
            Record r;r.i=i;r.worker=w;
            auto hash=[&](uint64_t x){
                x+=seed+0x9e3779b97f4a7c15ULL;x=(x^(x>>30))*0xbf58476d1ce4e5b9ULL;
                x=(x^(x>>27))*0x94d049bb133111ebULL;return x^(x>>31);
            };
            Request q;
            q.client=1+hash(i)%clients;
            q.cents=1;
            q.op="charge";
            q.orders=false;q.limit=1;
            q.key=prefix+"-"+to_string(i);
            r.kind="charge";
            if(scenario=="hot")q.client=1;
            if(scenario=="skew"&&i%10!=0)q.client=1+hash(i)%std::max<Id>(1,clients/100);
            if(scenario=="mix"&&i>=0){
                switch(i%10){
                    case 0:case 1:r.kind=q.op="get";q.key="";break;
                    case 2:case 3:r.kind=q.op="top-up";break;
                    case 4:r.kind="reject";q.cents=LLONG_MAX;break;
                    case 5:r.kind="replay";q.key=prefix+"-warm";q.client=1;break;
                }
            }
            if(scenario=="mix"&&i==-1){q.key=prefix+"-warm";q.client=1;}
            r.key=q.key;r.client=q.client;
            if(i>=0&&rate){
                r.due=origin+i*1000000000/rate;
                if(scenario=="soak"){
                    // A fixed minute consists of 30 s at 80/s, one second at 24000/s,
                    // then 29 s at 80/s. Keep one schedule across all bursts.
                    Id j=i%28720;
                    r.due=origin+i/28720*60000000000LL+(j<2400?j*12500000:
                        j<26400?30000000000LL+(j-2400)*1000000000/24000:
                        31000000000LL+(j-26400)*12500000);
                }
                if(now()<r.due)wait(r.due);
                if(now()-r.due>2'000'000'000LL){
                    r.rc=-1;r.end=now();logs.emplace_back(std::move(r));
                    if(logs.size()==1024)flush();
                    continue;
                }
            }
            if(cpu){
                r.send=now();
                if(memory>=q.cents)memory-=q.cents;
                r.response=to_string(memory);r.status=200;r.end=r.first=now();
            }else if(engine){
                r.send=now();
                try{
                    engine->begin();auto v=engine->run(q);engine->finish();
                    r.response=std::move(v.body);r.status=v.status;
                }catch(const Response& v){engine->undo();r.status=v.status;}
                r.end=r.first=now();
            }else h.perform(r,q);
            if(!r.due)r.due=r.send;
            if(j==-warm&&warm){r.kind="cold";r.due=t0;}
            else if(i<0)r.kind="warm";
            logs.emplace_back(std::move(r));
            if(logs.size()==1024)flush();
        }
        flush();
    });
    for(auto& t:threads)t.join();
    curl_global_cleanup();
    return !out;
}
