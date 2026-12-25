#pragma once
#include <charconv>
#include <algorithm>
#include <chrono>
#include <climits>
#include <cstdlib>
#include <memory>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <vector>
#include <iostream>

namespace tpe {
using std::string;
using std::string_view;
using Id = long long;
inline string env(const char* key, string fallback={}) {
    const char* v = std::getenv(key);
    return v ? v : fallback;
}
inline Id now() {
    using namespace std::chrono;
    return duration_cast<nanoseconds>(steady_clock::now().time_since_epoch()).count();
}
struct Request {
    Id client=0, cents=0;
    string op,key;
    int limit=50;
    bool orders=true;
    string before;
    Id last=0;
};
struct Response {
    int status;
    string body;
    string allow{};
};
struct Invoice {
    Id id,cents;
    string number,date,orders;
    bool paid;
};
Response issue(int,string,string,string extra={});
Response missing();
Response unavailable(int code=503);
Response success(const Request&,Id,string extra={});
Response decline(Id balance,Id amount);
Response conflict();
string eur(Id);
string cursor(Id,string_view,Id);
Response page(const Request&,Id,const std::vector<Invoice>&);
Request decode(string method,string path,string query,string media,string key,int keys,string body);
struct Engine {
    virtual ~Engine()=default;
    virtual Response run(const Request&)=0;
    virtual void begin() {}
    virtual void finish() {}
    virtual void undo() {}
};
struct AsyncPg:Engine {
    // One owner. submit sends one operation. complete drains all results,
    // returning nullopt if libpq still needs input or output readiness.
    virtual void submit(const Request&)=0;
    virtual int socket() const=0;
    virtual bool flushing() const=0;
    virtual std::optional<Response> complete(const Request&)=0;
};
std::unique_ptr<AsyncPg> session();
std::unique_ptr<Engine> pg();
std::unique_ptr<Engine> embedded();
inline std::unique_ptr<Engine> create(string mode){
    return mode=="E" ? embedded() : pg();
}
}
