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

The table shows mean weekly billing time across four runs per engine on
one machine. Customers kept making wallet payments throughout each run.

========================  ==============  ===========  =======  ==========
Orders / customers        Extra payments  Traditional  TPE      Time saved
========================  ==============  ===========  =======  ==========
6 million / 150,000       250 per second  57.90 s      15.93 s  **72.5%**
1 million / 25,000        500 per second  26.03 s      2.81 s   **89.2%**
========================  ==============  ===========  =======  ==========

The orders were already in PostgreSQL. In the six-million-order case,
billing settled 150,000 invoices. Payment p99 during billing fell from
3.25 to 2.27 ms, while peak anonymous memory rose from 88 to 154 MiB.
In a separate single run with 2.4 million customers, p99 rose from 5.33
to 8.33 ms. See the `benchmark method and trade-offs <https://github.com/VulkanVX/warehouse-billing/blob/v2.0.0/docs/agents/benchmark.md>`_.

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
