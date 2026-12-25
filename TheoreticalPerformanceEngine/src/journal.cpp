// Lab control only. Single file, single writer, one fixed-size debit per sync.
// No API, migrations, competing writers, history, receipts lookup or invoices.
#include "core.hpp"
#include <fcntl.h>
#include <unistd.h>
#include <cassert>
#include <filesystem>
#include <fstream>
#include <array>
#include <map>
#include <zlib.h>

using namespace tpe;
namespace {
struct Record {
    uint64_t op, client, cents, after;
    uint32_t checksum, end;
};
static_assert(sizeof(Record)==40);
uint32_t crc(Record& r){
    return crc32(0,reinterpret_cast<unsigned char*>(&r),offsetof(Record,checksum));
}
void require(bool v){if(!v)throw std::runtime_error("journal verification failed");}
void write_all(int fd,const void* bytes,size_t size){
    auto p=static_cast<const char*>(bytes);
    while(size){
        auto n=write(fd,p,size);
        if(n<0&&errno==EINTR)continue;
        require(n>0);p+=n;size-=n;
    }
}
constexpr unsigned marker=0x5EEDCAFE;
constexpr uint64_t initial=1'000'000'000;
Record debit(uint64_t op,uint64_t& balance){
    auto n=(op%31)+1;
    require(balance>=n);
    balance-=n;
    Record r{op,1,n,balance,0,marker};r.checksum=crc(r);return r;
}
}
int main(int argc,char** argv){
    if(argc!=4)return 2;
    std::filesystem::path path(argv[1]);
    size_t count=std::stoull(argv[2]),batch=std::stoull(argv[3]);
    require(batch>0&&batch<=1024&&count<=10000000);
    int dir=open(path.parent_path().c_str(),O_RDONLY|O_DIRECTORY);
    int fd=open(path.c_str(),O_CREAT|O_EXCL|O_RDWR,0600);
    require(fd>=0&&dir>=0&&!fsync(dir));
    std::vector<Id> times,sync;
    times.reserve(count);sync.reserve(count);
    std::vector<Record> pending;pending.reserve(batch);
    uint64_t balance=initial;
    for(size_t i=0;i<count;){
        pending.clear();
        Id start=now();
        for(size_t j=0;j<batch&&i<count;++j)pending.push_back(debit(++i,balance));
        write_all(fd,pending.data(),pending.size()*sizeof(Record));
        Id written=now();
        require(fdatasync(fd)==0);
        Id end=now();times.push_back(end-start);sync.push_back(end-written);
    }
    // A cut record in the final block is not acknowledged.
    Record tail=debit(count+1,balance);
    write_all(fd,&tail,sizeof(tail)/2);require(!fdatasync(fd));close(fd);
    Id start=now();
    fd=open(path.c_str(),O_RDWR);require(fd>=0);
    size_t n=0;uint64_t recovered=initial;
    for(;;){
        Record r{};
        auto len=read(fd,&r,sizeof(r));
        if(len==0)break;
        require(len>0);
        if(len!=sizeof(r)){require(ftruncate(fd,n*sizeof(r))==0&&!fdatasync(fd));break;}
        require(r.end==marker&&r.checksum==crc(r)&&r.op==++n&&r.client==1);
        require(debit(n,recovered).after==r.after);
    }
    Id replay=now()-start;
    require(n==count);
    const auto snap=path.string()+".snapshot";
    Id cut=now();
    int out=open(snap.c_str(),O_CREAT|O_EXCL|O_WRONLY,0600);
    require(out>=0);
    Record checkpoint{n,1,0,recovered,0,marker};
    checkpoint.checksum=crc(checkpoint);
    write_all(out,&checkpoint,sizeof(checkpoint));
    require(!fdatasync(out)&&!fsync(dir));close(out);
    Id snapshot=now()-cut;
    close(fd);close(dir);
    // Verified volatile checksum keeps the CPU-only transition observable.
    uint64_t check=0,mem=initial;
    start=now();
    for(size_t i=1;i<=1000000;++i)check+=debit(i,mem).checksum;
    Id cpu=now()-start;
    require(mem==initial-(1000000/31)*496-(1000000%31)*((1000000%31)+3)/2);
    std::cout<<"records="<<n<<" batch="<<batch<<" replay_ns="<<replay<<" snapshot_ns="<<snapshot
             <<" CPU_only_ns_op="<<cpu/1e6<<" checksum="<<check<<" recovered_balance="<<recovered<<"\n";
    std::ofstream csv(path.string()+".csv");
    csv<<"batch_ns,fdatasync_ns\n";
    for(size_t i=0;i<times.size();++i)csv<<times[i]<<","<<sync[i]<<"\n";
}
