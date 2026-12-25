#include "core.hpp"
#include <rapidjson/document.h>
#include <rapidjson/writer.h>
#include <rapidjson/stringbuffer.h>
#include <openssl/hmac.h>
#include <openssl/rand.h>
#include <algorithm>
#include <cctype>
#include <cstring>

namespace tpe {
using std::to_string;

string eur(Id n) {
    return to_string(n/100)+(n%100<10?".0":".")+to_string(n%100);
}
static string quote(const string& s){
    rapidjson::StringBuffer b;
    rapidjson::Writer<rapidjson::StringBuffer,rapidjson::UTF8<>,rapidjson::ASCII<>> w(b);
    if(!w.String(s.data(),s.size()))throw std::runtime_error("invalid text");
    string out;
    string_view encoded(b.GetString(),b.GetSize());
    for(size_t i=0;i<encoded.size();++i){
        if(encoded[i]=='/')out+='\\';
        out+=encoded[i];
        if(encoded[i]=='\\'){
            out+=encoded[++i];
            if(encoded[i]=='u')for(int j=0;j<4;++j)out+=char(tolower(encoded[++i]));
        }
    }
    return out;
}
Response issue(int code,string id,string title,string extra) {
    string slug=id;
    std::replace(slug.begin(),slug.end(),'_','-');
    return {code,"{\"type\":\"urn:warehouse:"+slug+"\",\"title\":"+quote(title)+
        ",\"status\":"+to_string(code)+",\"code\":"+quote(id)+extra+"}"};
}
Response missing(){return issue(404,"not_found","Not Found");}
Response conflict(){return issue(409,"idempotency_conflict","Key already used for a different operation or amount");}
Response unavailable(int code){
    unsigned char b[16]{};
    if(RAND_bytes(b,16)!=1)std::terminate();
    b[6]=(b[6]&15)|64;b[8]=(b[8]&63)|128;
    string id;
    for(int i=0;i<16;++i){
        if(i==4||i==6||i==8||i==10)id+='-';
        for(int shift:{4,0})id+="0123456789abcdef"[(b[i]>>shift)&15];
    }
    return issue(code,code==503?"service_unavailable":"internal_error",
                 code==503?"Service Unavailable":"Internal Server Error",",\"request_id\":\""+id+"\"");
}
Response success(const Request& q,Id balance,string extra){
    return {200,"{\"client_id\":"+to_string(q.client)+",\"currency\":\"EUR\",\"balance\":\""+eur(balance)+"\""+extra+"}"};
}
Response decline(Id b,Id c){
    return issue(409,"insufficient_funds","Insufficient funds",",\"currency\":\"EUR\",\"balance\":\""+
        eur(b)+"\",\"requested\":\""+eur(c)+"\",\"shortfall\":\""+eur(c-b)+"\"");
}
static Id positive(string_view s){
    Id x=0;
    if(s.empty()||s.front()=='0')return 0;
    auto [p,ec]=std::from_chars(s.data(),s.data()+s.size(),x);
    return ec==std::errc{}&&p==s.data()+s.size()&&x>0?x:0;
}
static Id amount(string body) {
    rapidjson::Document json;
    constexpr auto flags=rapidjson::kParseNumbersAsStringsFlag|rapidjson::kParseValidateEncodingFlag|rapidjson::kParseIterativeFlag;
    json.Parse<flags>(body.data(),body.size());
    if(json.HasParseError()||body.find('\0')!=string::npos)throw issue(400,"invalid_json","Malformed JSON");
    auto shape=[](){return issue(422,"invalid_amount","Expected an object with only an amount field");};
    if(!json.IsObject()||!json.MemberCount())throw shape();
    for(auto i=json.MemberBegin();i!=json.MemberEnd();++i)
        if(string_view(i->name.GetString(),i->name.GetStringLength())!="amount")throw shape();
    if(json.MemberCount()!=1)throw issue(400,"invalid_json","Duplicate JSON property");
    auto bad=[](){return issue(422,"invalid_amount","Expected plain EUR with up to two fractional digits.");};
    auto& x=json.MemberBegin()->value;
    if(!x.IsString())throw bad();
    string_view raw(x.GetString(),x.GetStringLength());
    auto dot=raw.find('.');
    if(raw.empty()||dot==0||(dot!=string::npos&&(dot+1==raw.size()||dot+3<raw.size())))throw bad();
    Id v=0;
    bool overflow=false;
    auto digit=[&](int n){
        if(n<0||n>9)throw bad();
        if(v>(LLONG_MAX-n)/10)overflow=true;
        else v=v*10+n;
    };
    for(size_t i=0;i<raw.size();i++)if(i!=dot)digit(raw[i]-'0');
    if(dot==string::npos)digit(0);
    if(dot==string::npos||dot+2==raw.size())digit(0);
    if(overflow||v==0)throw issue(422,"invalid_amount","Cents are outside the positive integer range.");
    return v;
}

string cursor(Id client,string_view date,Id last){
    const static string key=env("TPE_KEY");
    if(key.empty())throw std::runtime_error("missing cursor key");
    string pos=string(date)+"|"+to_string(last);
    string msg="invoice-page|"+to_string(client)+"|"+pos;
    unsigned char mac[32]; unsigned int len=0;
    if(!HMAC(EVP_sha256(),key.data(),key.size(),(const unsigned char*)msg.data(),msg.size(),mac,&len)||len!=32)
        throw std::runtime_error("cursor");
    pos+='|'; pos.append((char*)mac,len);
    string out(4*((pos.size()+2)/3)+1,'\0');
    out.resize(EVP_EncodeBlock((unsigned char*)out.data(),(const unsigned char*)pos.data(),pos.size()));
    std::replace(out.begin(),out.end(),'+','-');std::replace(out.begin(),out.end(),'/','_');
    while(out.back()=='=')out.pop_back();
    return out;
}
static void parseCursor(Request& q,string token){
    auto bad=[](){return issue(422,"invalid_page","Invalid cursor");};
    if(token.size()>160||token.empty())throw bad();
    string in=token;
    std::replace(in.begin(),in.end(),'-','+');std::replace(in.begin(),in.end(),'_','/');
    while(in.size()%4)in+='=';
    string raw(in.size(),'\0');
    if(EVP_DecodeBlock((unsigned char*)raw.data(),(const unsigned char*)in.data(),in.size())<0)throw bad();
    size_t i=raw.find('|'),j=raw.find('|',i+1);
    if(i!=27||j==string::npos)throw bad();
    q.before=raw.substr(0,i);q.last=positive(raw.substr(i+1,j-i-1));
    if(!q.last)throw bad();
    auto expected=cursor(q.client,q.before,q.last);
    if(expected.size()!=token.size()||CRYPTO_memcmp(expected.data(),token.data(),token.size()))throw bad();
}
static string urlDecode(string_view s){
    string out;
    for(size_t i=0;i<s.size();++i){
        if(s[i]=='%'&&i+2<s.size()){
            unsigned n=0;
            auto [end,ec]=std::from_chars(s.data()+i+1,s.data()+i+3,n,16);
            if(ec==std::errc{}&&end==s.data()+i+3){out+=char(n);i+=2;continue;}
        }
        out+=s[i]=='+'?' ':s[i];
    }
    return out;
}
Request decode(string method,string path,string query,string media,string key,int keys,string body){
    Request q;
    path=urlDecode(path);
    while(path.ends_with('/'))path.pop_back();
    if(!path.starts_with("/clients/"))throw missing();
    size_t slash=path.find('/',9);
    auto id=path.substr(9,slash-9);
    if(id.empty()||id[0]=='0'||id.size()>19||id.find_first_not_of("0123456789")!=string::npos)throw missing();
    q.client=positive(id);
    q.op=slash==string::npos?"get":path.substr(slash+1);
    const bool read=slash==string::npos;
    if(!read&&q.op!="charge"&&q.op!="top-up")throw missing();
    if(read?(method!="GET"&&method!="HEAD"):(method!="POST")){
        auto r=issue(405,"method_not_allowed","Method Not Allowed");
        r.allow=read?"GET, HEAD":"POST";throw r;
    }
    if(!q.client)throw missing();
    if(read){
        string limit="50",include="1";
        std::optional<string> position;
        auto invalid=[](){return issue(422,"invalid_page","Invalid page size or query parameters");};
        string_view left=query;
        while(!left.empty()){
            auto n=left.find('&');
            auto pair=left.substr(0,n);
            left=n==string::npos?string_view{}:left.substr(n+1);
            if(pair.empty())continue;
            auto cut=pair.find('=');
            auto k=urlDecode(pair.substr(0,cut)),v=cut==string::npos?"":urlDecode(pair.substr(cut+1));
            if(k=="limit")limit=v;
            else if(k=="include_orders"||k.starts_with("include_orders["))include=k=="include_orders"?v:"bad";
            else if(k=="cursor"||k.starts_with("cursor["))position=k=="cursor"?v:"";
            else throw invalid();
        }
        auto l=positive(limit);
        if(!l||l>100)throw invalid();
        q.limit=l;
        if(include!="0"&&include!="1")throw issue(422,"invalid_page","Expected include_orders to be 0 or 1");
        q.orders=include=="1";
        if(position)parseCursor(q,*position);
        return q;
    }
    if(body.size()>8192)throw issue(413,"body_too_large","Request body exceeds 8192 bytes");
    media=media.substr(0,media.find(';'));
    while(!media.empty()&&isspace((unsigned char)media.back()))media.pop_back();
    if(strcasecmp(media.c_str(),"application/json"))throw issue(415,"unsupported_media_type","Expected application/json");
    if(keys&&(keys!=1||key.empty()||key.size()>128||std::any_of(key.begin(),key.end(),
        [](unsigned char ch){return ch<33||ch>126||ch==',';})))
        throw issue(400,"invalid_key","Expected one key of 1–128 visible ASCII bytes without commas");
    q.cents=amount(std::move(body));q.key=std::move(key);
    return q;
}
Response page(const Request& q,Id balance,const std::vector<Invoice>& list){
    string extra=",\"invoices\":[";
    int count=std::min(q.limit,(int)list.size());
    for(int i=0;i<count;++i){
        auto& row=list[i];
        if(i)extra+=',';
        extra+="{\"id\":"+to_string(row.id)+",\"number\":"+quote(row.number)+",\"issued_at\":"+quote(row.date);
        if(q.orders)extra+=",\"order_ids\":["+row.orders+"]";
        extra+=",\"total\":\""+eur(row.cents)+"\",\"status\":\""+(row.paid?"paid":"open")+"\"}";
    }
    extra+="],\"next_cursor\":";
    extra+=count<(int)list.size()?quote(cursor(q.client,list[count-1].date,list[count-1].id)):"null";
    return success(q,balance,extra);
}
}
