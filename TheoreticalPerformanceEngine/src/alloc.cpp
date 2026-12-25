#include <cstdlib>
#include <atomic>
#include <new>
static std::atomic<unsigned long> n=0,bytes=0;
unsigned long allocations(){return n.load();}
unsigned long allocated_bytes(){return bytes.load();}
void* operator new(std::size_t size){
    if(void* p=std::malloc(size?size:1)){
        n.fetch_add(1,std::memory_order_relaxed);
        bytes.fetch_add(size,std::memory_order_relaxed);
        return p;
    }
    throw std::bad_alloc();
}
void operator delete(void* p) noexcept{std::free(p);}
void operator delete(void* p,std::size_t) noexcept{std::free(p);}
