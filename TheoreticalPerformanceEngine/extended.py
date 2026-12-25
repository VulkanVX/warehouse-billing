from study import *
if __name__=="__main__":
    pin(distribution()[0])
    try:
        # Keep this set separate from the predeclared matched series.
        for i in range(5):
            for m in 'CE' if i%2==0 else 'EC':
                trial(m,f"near-{m}-{i}",clients=4096,n=1500,r=500,w=16)
        os.environ.update(SHORT_BUSY="1",YIELD_US="200",INDEX_BILL="1")
        for m in "CE":
            trial(m,f"large-{m}",w=16,clients=150000,orders=40,r=100,weekly=100)
        reset("C")
        trace=OUT/"libpq.txt"
        trace.unlink(missing_ok=True)
        assert not probe("D",32,1,0,1000,"protocol",OUT/"protocol.tsv",TPE_TRACE_SQL=str(trace)).wait()
        t=trace.read_text()
        assert t.count("ReadyForQuery")==43 and t.count("ParseComplete")==3
        assert t.count("BindComplete")==40 and t.count("CommandComplete")==40
        print("Three preparations, 40 binds and 43 completions through ReadyForQuery")
    finally:pin(sorted(os.sched_getaffinity(0)))
