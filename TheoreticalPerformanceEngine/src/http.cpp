#include "core.hpp"
#include <event2/event.h>
#include <event2/thread.h>
#include <event2/http.h>
#include <event2/keyvalq_struct.h>
#include <event2/buffer.h>
#include <condition_variable>
#include <deque>
#include <thread>
#include <csignal>
#include <cstring>
#include <sys/socket.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <unistd.h>
#include <sys/eventfd.h>
#include <sys/epoll.h>
#include <sys/un.h>
#ifdef TPE_TRAIN
extern "C" void __gcov_dump() __attribute__((weak));
#endif
#ifdef TPE_ALLOCATIONS
extern unsigned long allocations(), allocated_bytes();
#endif

namespace tpe {
namespace {
using namespace std::chrono;
struct Task {
    evhttp_request* raw;
    Request q{};
    Response r{0,{}};
    Id start=now(),queued=0,active=0,done=0;
};
event_base* base;
std::mutex guard;
std::condition_variable available;
std::deque<std::unique_ptr<Task>> waiting;
const string mode=env("MODE","C");
const int capacity=std::clamp(atoi(env("QUEUE","256").c_str()),1,8192);
const int batch=mode=="E"?std::clamp(atoi(env("GROUP","1").c_str()),1,128):1;
const int delay=std::clamp(atoi(env("DELAY_US","0").c_str()),0,2000);
const string fail=env("TPE_TEST_FAULT");
const bool trace=env("TRACE","1")=="1";
void reply(evutil_socket_t,short,void* arg){
    std::unique_ptr<Task> t(static_cast<Task*>(arg));
    auto raw=t->raw;
    if(!evhttp_request_get_connection(raw)){evhttp_request_free(raw);return;}
    auto* out=evhttp_request_get_output_headers(raw);
    auto& r=t->r;
#ifdef TPE_ALLOCATIONS
    static unsigned long replies=0;
    if(++replies%1000==0)
        std::cerr<<replies<<","<<allocations()<<","<<allocated_bytes()<<"\n";
#endif
    evhttp_add_header(out,"Cache-Control","no-store, private");
    evhttp_add_header(out,"Content-Type",r.status==200?"application/json":"application/problem+json");
    if(!r.allow.empty())evhttp_add_header(out,"Allow",r.allow.c_str());
    if(auto pos=r.body.find("\"request_id\":\"");r.status>=500&&pos!=string::npos)
        evhttp_add_header(out,"X-Request-ID",r.body.substr(pos+14,36).c_str());
    if(trace&&t->done){
        char b[192];
        snprintf(b,sizeof b,"%lld,%lld,%lld,%lld,%lld",t->start,t->queued,t->active,t->done,now());
        evhttp_add_header(out,"X-TPE-Ns",b);
    }
    auto* bytes=evhttp_request_get_output_buffer(raw);
    evbuffer_add(bytes,r.body.data(),r.body.size());
    evhttp_send_reply(raw,r.status,nullptr,bytes);
}
void worker(std::unique_ptr<Engine> engine){
    std::vector<std::unique_ptr<Task>> tasks;
    tasks.reserve(batch);
    for(;;){
        {
            std::unique_lock lock(guard);
            available.wait(lock,[]{return !waiting.empty();});
            // Never delay an isolated request. A backlog can share a bounded window.
            if(delay&&waiting.size()>1&&int(waiting.size())<batch)
                available.wait_for(lock,microseconds(delay),[]{return int(waiting.size())>=batch;});
            while(!waiting.empty()&&int(tasks.size())<batch){
                tasks.emplace_back(std::move(waiting.front()));waiting.pop_front();
            }
        }
        try {
            for(auto& t:tasks)t->active=now();
            if(engine)engine->begin();
            for(auto& t:tasks){
                if(t->active-t->queued>4'000'000'000LL)t->r=unavailable();
                else t->r=engine?engine->run(t->q):success(t->q,10000-t->q.cents);
            }
            if(fail=="before_sync"&&tasks.front()->q.op!="get")_exit(71);
            if(engine)engine->finish();
            if(fail=="after_sync"&&tasks.front()->q.op!="get")_exit(72);
            if(fail=="lost_ack")throw unavailable();
        }catch(const Response& r){
            if(engine)engine->undo();
            for(auto& t:tasks)t->r=r;
        }catch(const std::exception& e){
            if(engine)engine->undo();
            for(auto& t:tasks)t->r=unavailable();
            std::cerr<<e.what()<<'\n';
        }
        for(auto& t:tasks){
            t->done=now();
            if(event_base_once(base,-1,EV_TIMEOUT,reply,t.release(),nullptr))std::terminate();
        }
        tasks.clear();
    }
}
int wake=-1;
struct Slot {
    std::unique_ptr<AsyncPg> connection;
    std::unique_ptr<Task> task;
    void finish(Response response){
        task->done=now();task->r=std::move(response);
        if(event_base_once(base,-1,EV_TIMEOUT,reply,task.release(),nullptr))std::terminate();
    }
};
void multiplex(std::vector<Slot> slots){
    int ep=epoll_create1(EPOLL_CLOEXEC);
    epoll_event signal{};signal.events=EPOLLIN;
    if(epoll_ctl(ep,EPOLL_CTL_ADD,wake,&signal))std::terminate();
    auto watch=[&](Slot& s,int action){
        epoll_event e{};
        e.events=EPOLLIN;
        if(s.connection->flushing())e.events|=EPOLLOUT;
        e.data.ptr=&s;
        if(epoll_ctl(ep,action,s.connection->socket(),&e)<0)throw unavailable();
    };
    for(;;){
        epoll_event events[65];
        int n=epoll_wait(ep,events,65,1000);
        if(n<0&&errno!=EINTR)std::terminate();
        for(int i=0;i<n;++i){
            if(!events[i].data.ptr){
                uint64_t count;
                if(read(wake,&count,sizeof count)<0&&errno!=EAGAIN)std::terminate();
                continue;
            }
            Slot& s=*static_cast<Slot*>(events[i].data.ptr);
            try{
                auto answer=s.connection->complete(s.task->q);
                if(answer){
                    if(epoll_ctl(ep,EPOLL_CTL_DEL,s.connection->socket(),nullptr))throw unavailable();
                    s.finish(std::move(*answer));
                }else watch(s,EPOLL_CTL_MOD);
            }catch(const Response& r){s.connection.reset();s.finish(r);}
        }
        for(auto& s:slots){
            if(s.task&&now()-s.task->active>62000000000LL){s.connection.reset();s.finish(unavailable());}
            while(!s.task){
                {
                    std::lock_guard lock(guard);
                    if(waiting.empty())break;
                    s.task=std::move(waiting.front());waiting.pop_front();
                }
                s.task->active=now();
                try{
                    if(s.task->active-s.task->queued>4'000'000'000LL)throw unavailable();
                    if(!s.connection)s.connection=session();
                    s.connection->submit(s.task->q);
                    watch(s,EPOLL_CTL_ADD);
                }catch(const Response& r){s.connection.reset();s.finish(r);}
                catch(const std::exception&){s.connection.reset();s.finish(unavailable());}
            }
        }
    }
}
void receive(evhttp_request* raw,void*){
    std::unique_ptr<Task> t(new Task{raw});
    auto* headers=evhttp_request_get_input_headers(raw);
    try {
        if(mode=="fixed"){t->r={200,R"({"client_id":1,"currency":"EUR","balance":"99.99"})"};return reply(0,0,t.release());}
        auto* uri=evhttp_request_get_evhttp_uri(raw);
        if(!uri||!evhttp_uri_get_path(uri))throw missing();
        auto* query=evhttp_uri_get_query(uri);
        auto* type=evhttp_find_header(headers,"Content-Type");
        int count=0;string key;
        for(auto h=headers->tqh_first;h;h=h->next.tqe_next)
            if(!strcasecmp(h->key,"Idempotency-Key")){++count;key=h->value;}
        auto* data=evhttp_request_get_input_buffer(raw);
        size_t len=evbuffer_get_length(data);
        string body(std::min<size_t>(len,8193),'\0');
        evbuffer_copyout(data,body.data(),body.size());
        auto m=evhttp_request_get_command(raw);
        const char* method=m==EVHTTP_REQ_GET?"GET":m==EVHTTP_REQ_HEAD?"HEAD":m==EVHTTP_REQ_POST?"POST":"OTHER";
        t->q=decode(method,evhttp_uri_get_path(uri),query?query:"",type?type:"",std::move(key),count,std::move(body));
        {
            std::lock_guard lock(guard);
            if(int(waiting.size())>=capacity)throw unavailable();
            t->queued=now();
            evhttp_request_own(raw);
            waiting.emplace_back(std::move(t));
        }
        if(wake>=0){
            uint64_t one=1;
            if(write(wake,&one,sizeof one)<0&&errno!=EAGAIN)std::terminate();
        }else available.notify_one();
    }catch(const Response& r){t->r=r;reply(0,0,t.release());}
}
}
}
int main(int argc,char** argv){
    using namespace tpe;
    std::signal(SIGPIPE,SIG_IGN);
    if(evthread_use_pthreads())return 2;
    base=event_base_new();
#ifdef TPE_TRAIN
    // Test harness stops this binary after all training responses are observed.
    auto* dump=evsignal_new(base,SIGTERM,[](int,short,void*){if(__gcov_dump)__gcov_dump();_exit(0);},nullptr);
    event_add(dump,nullptr);
#endif
    auto* server=evhttp_new(base);
    evhttp_set_timeout(server,65);
    evhttp_set_max_body_size(server,1024*1024);
    evhttp_set_max_headers_size(server,32768);
    evhttp_set_allowed_methods(server,0x1ff);
    evhttp_set_gencb(server,receive,nullptr);
    auto local=env("TPE_HTTP_SOCKET");
    evhttp_bound_socket* sock=nullptr;
    if(!local.empty()){
        sockaddr_un un{};
        if(local.size()>=sizeof(un.sun_path))return 2;
        un.sun_family=AF_UNIX;
        std::memcpy(un.sun_path,local.c_str(),local.size()+1);
        auto fd=socket(AF_UNIX,SOCK_STREAM|SOCK_NONBLOCK|SOCK_CLOEXEC,0);
        if(fd<0||bind(fd,(sockaddr*)&un,sizeof un)||listen(fd,256))return 2;
        sock=evhttp_accept_socket_with_handle(server,fd);
    }else sock=evhttp_bind_socket_with_handle(server,"127.0.0.1",argc>1?atoi(argv[1]):0);
    if(!sock)return 2;
    auto fd=evhttp_bound_socket_get_fd(sock);
    int on=1;
    setsockopt(fd,IPPROTO_TCP,TCP_NODELAY,&on,sizeof on);
    sockaddr_in addr{};socklen_t n=sizeof addr;
    getsockname(fd,(sockaddr*)&addr,&n);
    int jobs=mode=="E"?1:std::clamp(atoi(env("WORKERS","4").c_str()),1,64);
    if(mode=="X"){
        wake=eventfd(0,EFD_CLOEXEC|EFD_NONBLOCK);
        if(wake<0)return 2;
        std::vector<Slot> slots(jobs);
        for(auto& s:slots)s.connection=session();
        std::thread(multiplex,std::move(slots)).detach();
    }else{
        for(int i=0;i<jobs;++i)
            std::thread(worker,(mode=="fixed"||mode=="validate")?nullptr:create(mode)).detach();
    }
    std::cout<<(local.empty()?ntohs(addr.sin_port):80)<<std::endl;
    return event_base_dispatch(base);
}
