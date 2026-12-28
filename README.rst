Warehouse Billing
=================

Weekly invoicing and prepaid EUR wallets in Laravel 12 and PostgreSQL 17.
I separated the original **Traditional** service and the optimized **TPE**
(Theoretical Performance Engine) so either can run independently.

`Download the project ZIP <https://github.com/VulkanVX/warehouse-billing/releases/latest/download/warehouse-billing.zip>`_
· `Download the offline HTML demo <https://github.com/VulkanVX/warehouse-billing/releases/latest/download/warehouse-billing-demo.html>`_

Try it locally
--------------

Extract the ZIP. Start Docker with Linux containers and Compose 2.20 or newer.
In the folder containing this README, run::

    docker compose up

Once the services are ready, open the `live demo <http://127.0.0.1:8090/>`_
on this computer. Choose **Bill now**, select Mantas and **Add money** (€30).
His €50 wallet pays the €80 invoice. Open **Inspect backend** to follow the
transaction. **Send again** should leave his balance at €0.

In **Live demo**, choose **Traditional** or **TPE** to switch between isolated
sample warehouses. The default `Traditional API <http://127.0.0.1:8000/clients/2>`_
keeps its own data. Use fresh volumes and synthetic data on this computer only.
To stop, press Ctrl+C and run ``docker compose down``.

What TPE improves
-----------------

TPE keeps Laravel workers ready between requests, checks invoice links in
groups and schedules up to two independent wallet groups at a time. When
payment activity increases, it can reduce concurrency. Both services lock
wallets and commit the balance, journal entries and keyed response together.

Weekly billing ran on one machine while customers made €0.01 charges and
top-ups at a fixed rate. The orders were already in PostgreSQL. **Runs**
counts trials per engine. The first two rows show means. The last two
are exploratory, with one run each.

==================  =========  ==========  ===========  ========  ==========  ====
Workload            Customers  Payments/s  Traditional  TPE       Time saved  Runs
==================  =========  ==========  ===========  ========  ==========  ====
6M orders           150,000    250         57.90 s      15.93 s   **72.5%**   4
1M orders           25,000     500         26.03 s      2.81 s    **89.2%**   4
6M, more customers  2,400,000  250         474.07 s     170.46 s  **64.0%**   1
6M, older bills     150,000    250         52.58 s      19.27 s   **63.3%**   1
==================  =========  ==========  ===========  ========  ==========  ====

Each order cost €0.10. Customers had 40 orders each, except in the
**more customers** case, where they had two or three. **Older bills** added
225,000 unpaid €1 invoices to the 150,000 new invoices.

With 150,000 customers and no older bills, payment p99 fell from 3.25
to 2.27 ms, while peak anonymous memory rose from 88 to 154 MiB.
With 2.4 million customers, p99 rose from 5.33 to 8.33 ms. The
\`benchmark method and trade-offs <https://github.com/VulkanVX/warehouse-billing/blob/v2.0.0/docs/agents/benchmark.md>\`_
cover the database limits, timing windows and individual workloads.

Explore the implementation
--------------------------

Open ``demo/index.html`` directly for offline tours and simulation.
Choose **Project map** beside **Decisions** to explore the two services
by folder and line count. **Show supporting files** includes configuration,
tests and dependency metadata. **What is TPE?** opens the same guide with
the 49-metric comparison, code diff and end-to-end flow.

* `System flow <docs/system-flow.svg>`_ · startup, billing, payments, retries and reconciliation
* `Verification <docs/verification.txt>`_ · results and checks you can repeat
* `API contract <docs/openapi.yaml>`_ · requests and responses

An account billing restriction previously prevented GitHub Actions from
starting. To run the same checks locally, use ``sh scripts/ci.sh`` from a
Git checkout. The ZIP omits the test harness.

The standalone folders are ``stacks/traditional/`` (port 8000) and
``stacks/tpe/`` (port 8001). Run ``docker compose up`` inside either one.
If 8000 is occupied, use ``docker compose -f compose.dual.yaml up --build``
from the root to launch just the demos.
