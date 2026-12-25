from study import *
def representative():
    reset('C',10000,20)
    # Model the FK lookup on both the initial and growing table before and after fresh statistics.
    def explain(sqltext):
        return sql("begin; EXPLAIN (ANALYZE, BUFFERS, WAL, SETTINGS) "+sqltext+";rollback;")
    def fk():
        return explain('SELECT 1 FROM ONLY invoices x WHERE client_id=1000 AND id=1000 FOR KEY SHARE OF x')
    texts={"initial_fk":fk(),"posting":explain("SELECT * FROM tpe.post(123,'charge',10,'plan')"),
           "receipt":explain("select * from request_receipts where client_id=123 and key='plan'"),
           "wallet":explain("select balance_cents from clients where id=123 for no key update")}
    sql("""BEGIN;
    INSERT INTO invoices(client_id,total_cents) SELECT id,200 FROM clients WHERE id<=5000 ORDER BY id;
    UPDATE orders SET invoice_id=client_id WHERE client_id<=5000;COMMIT;""")
    texts["grown_fk"]=fk()
    texts["ready"]=explain("select distinct client_id from orders where invoice_id is null and status='arrived' and client_id>4000 order by client_id limit 500")
    texts["ready_write"]=explain("insert into orders(client_id,status,amount_cents) select 1,'arrived',10 from generate_series(1,10000)")
    texts["no_ready_write"]=sql("begin;drop index orders_ready;explain(analyze,buffers,wal) insert into orders(client_id,status,amount_cents) select 1,'arrived',10 from generate_series(1,10000);rollback;")
    texts["no_ready"]=sql("begin;drop index orders_ready;explain(analyze,buffers,wal) select distinct client_id from orders where invoice_id is null and status='arrived' and client_id>4000 order by client_id limit 500;rollback;")
    sql('analyze invoices;')
    texts["fresh_fk"]=fk()
    (OUT/"plans.json").write_text(json.dumps(texts,indent=2))
    print({k:v.splitlines()[0][:64] for k,v in texts.items()})
def profile_test():
    for setting in (1,0):
        os.environ['INDEX_BILL']=str(setting)
        sql("select pg_stat_statements_reset();")
        trial('C',f"cli-index-{setting}",w=16,clients=10000,orders=20,r=100,weekly=100)
        t=sql("""select calls,round(total_exec_time::numeric,3),round(mean_exec_time::numeric,5),
           shared_blks_hit,shared_blks_read,wal_bytes,left(regexp_replace(query,'[[:space:]]+',' ','g'),160)
           from pg_stat_statements order by total_exec_time desc limit 25;""")
        (OUT/f"queries-{setting}.txt").write_text(t)
        print(t.splitlines()[0][:125])
if __name__=="__main__":
    pin(distribution()[0])
    try:profile_test();representative()
    finally:pin(sorted(os.sched_getaffinity(0)))
