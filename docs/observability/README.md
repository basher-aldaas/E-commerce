# Requirement 6 — Monitoring and observability

What was asked, and where it is:

| Requirement | Where |
|---|---|
| Prometheus metrics in Grafana: requests per instance, response time, errors, queue size | Grafana dashboard **E-commerce: overview** (`docker/grafana/dashboards/ecommerce-overview.json`) |
| At least 2 alerts: queue full, errors rising | `docker/prometheus/alerts.yml` (5 rules), shown in Alertmanager |
| JSON logs with a Correlation ID across the app, the warehouse service and the worker | `storage/logs/<service>/*.json`, searchable in Grafana (Loki) |
| No passwords or secrets in logs | `App\Logging\RedactSecrets` (PHP) and `redact()` (Python), checked in [`evidence/no-secrets-in-logs.txt`](evidence/no-secrets-in-logs.txt) |
| Proof: dashboard under load | [`evidence/01-dashboard-under-load.png`](evidence/01-dashboard-under-load.png) + [`evidence/k6-load.txt`](evidence/k6-load.txt) |
| Proof: an alert fires when a service is stopped | [`evidence/02`–`05`](evidence/) screenshots + [`evidence/alert-drill-*.txt`](evidence/) |
| Proof: the trace of one order from start to end | [`evidence/06-order-trace-grafana.png`](evidence/06-order-trace-grafana.png) + [`evidence/order-trace.txt`](evidence/order-trace.txt) |

All evidence was produced on 2026-11-30/12-01 on this project's Docker stack.

## Architecture

```
                      ┌──────────── metrics (pull, every 5s) ─────────────┐
 app1/app2/app3:8000/metrics ─┐                                           │
 rabbitmq:15692/metrics/per-object ─┼──► Prometheus :9090 ──► Alertmanager :9093 (UI only)
 warehouse:9100/metrics ──────┘           │  alerts.yml
                                           ▼
                                      Grafana :3000  ◄── Loki :3100 ◄── Promtail ◄── storage/logs/* (read-only)
                                                                                     ▲
     nginx · api (app1-3) · outbox-relay · workers · warehouse — each writes its own JSON file
```

| Service | Image | URL (this machine only) | Config |
|---|---|---|---|
| Prometheus | `prom/prometheus:v3.5.0` | http://localhost:9090 | `docker/prometheus/prometheus.yml`, `alerts.yml` |
| Alertmanager | `prom/alertmanager:v0.28.1` | http://localhost:9093 | `docker/alertmanager/alertmanager.yml` |
| Loki | `grafana/loki:3.5.5` | http://localhost:3100 (API) | `docker/loki/loki.yml` |
| Promtail | `grafana/promtail:3.5.5` | — | `docker/promtail/promtail.yml` |
| Grafana | `grafana/grafana:12.1.1` | http://localhost:3000 (`admin` / `admin`, override with `GRAFANA_ADMIN_USER` / `GRAFANA_ADMIN_PASSWORD`) | `docker/grafana/provisioning/`, `docker/grafana/dashboards/` |

All ports are bound to `127.0.0.1`. Everything starts with the rest of the stack:
`docker compose up -d`. Data sources and the dashboard are provisioned from
files — nothing to click. Edit the dashboard JSON file, not the UI copy.

## 1. Correlation ID

One id follows a request through every process:

```
client ──X-Correlation-ID──► Nginx ──header──► Laravel (Context) ──gRPC metadata x-correlation-id──► warehouse (contextvar)
                                                   │
                                                   └─ outbox payload.correlation_id ──► relay ──AMQP property correlation_id──► worker
```

- **Nginx** accepts the client's `X-Correlation-ID` only if it matches
  `^[A-Za-z0-9._:-]{8,128}$`, otherwise uses its own `$request_id`. It writes it
  in its access log and forwards it to the API.
- **Laravel**: `AssignCorrelationId` middleware (first in the stack) stores it in
  `Illuminate\Support\Facades\Context`, so every log line gets
  `extra.correlation_id`, and returns it in the response header.
- **Warehouse call**: `GrpcWarehouseGateway` sends it as gRPC metadata; the Python
  servicer puts it in a `contextvars.ContextVar` for the duration of the call.
- **Async path**: `Outbox::record()` saves it inside the event payload; the relay
  logs under it and publishes it as the AMQP `correlation_id` property; the worker
  reads it back. Both use `CorrelationId::within()`, which restores the previous
  id afterwards — one long-running process handles many messages.

## 2. JSON logs

| Service | File (bind-mounted, survives container re-creation) | Written by |
|---|---|---|
| Nginx | `storage/logs/nginx/access.json` (every request), `error.json` (5xx only), `error.log` (Nginx's own errors, plain text) | Nginx `log_format json_access` |
| API | `storage/logs/laravel/app1.json` … `app3.json` (+ `scheduler.json`) | Monolog `json` channel |
| Outbox relay | `storage/logs/outbox/outbox-relay.json` | Monolog `json` channel |
| Workers | `storage/logs/workers/worker1.json` … `worker3.json` | Monolog `json` channel |
| Warehouse | `storage/logs/warehouse/warehouse.json` | Python `JsonFormatter` |

One file per process, so three instances never write the same file. PHPUnit
writes to `storage/logs/testing/`. Each service writes its own logs; Promtail
only reads them.

**Secrets.** Every Monolog handler gets the `RedactSecrets` processor (via the
`StructuredLogging` tap); the Python formatter runs the same rules. A key that
looks like `password`, `token`, `secret`, `authorization`, `api_key`, `cookie`,
`jwt`, `credential`, `cvv`, `card_number` has its value replaced by `[REDACTED]`;
inside free text, `Bearer …`, JWTs (`eyJ…`) and `password=…` style pairs are
masked. Proof: a scan of all 20,900+ lines in Loki and on disk finds 0 matches
([`evidence/no-secrets-in-logs.txt`](evidence/no-secrets-in-logs.txt)).

**Loki labels:** `service` (`nginx`, `api`, `outbox-relay`, `worker`,
`warehouse`), `instance` (from the file name), `level`. The correlation id has a
new value per request, so it is **structured metadata**, not a label:

```logql
{service=~".+"} | correlation_id="dc77144bca829a4b32223ce942a74e1f"
```

## 3. Metrics

| Metric | Source | Type | Use |
|---|---|---|---|
| `ecommerce_http_requests_total{instance,method,route,status}` | API | counter | requests per instance, errors by status |
| `ecommerce_http_request_duration_seconds{instance,method,route}` | API | histogram (50 ms – 10 s) | p50 / p95 response time |
| `ecommerce_http_server_errors_total{instance}` | API | counter, no other labels | 5xx rate (alert) |
| `ecommerce_outbox_pending_messages` | API (read at scrape time) | gauge | events not yet published — query with `max()` |
| `rabbitmq_queue_messages_ready / _unacked / _consumers{queue}` | RabbitMQ built-in plugin | gauge | queue size, consumers |
| `warehouse_grpc_requests_total{method,grpc_status}` | warehouse | counter | gRPC calls |
| `warehouse_grpc_request_duration_seconds{method}` | warehouse | histogram | gRPC latency |
| `up{job,instance}` | Prometheus | — | is the target reachable |

`route` is the route **pattern** (`/api/v1/products/{product}`), never the URL,
so ids do not create new series; unknown URLs share `route="unmatched"`.

PHP has no shared memory between requests, so the API keeps its counters in
**Redis DB 2** (DB 0 = data, DB 1 = cache) under a per-instance prefix
`ecommerce_metrics:<hostname>:`. Prometheus scrapes each instance directly
(`app:8000`, `app2:8000`, `app3:8000` — not through Nginx, which picks one at
random and returns 404 for `/metrics`). If Redis is down, requests still succeed
(a warning is logged) and `/metrics` answers 503, so Prometheus shows `up = 0`
instead of empty numbers.

**A hidden pitfall that was fixed.** A labelled counter appears in Prometheus
only after its first increment, already holding its value, so `rate()` sees no
increase: in a first test, 5 × 503 showed as 0 errors. `http_server_errors_total`
therefore has no extra labels and is created at 0 on every scrape; with it the
same test shows the 5 errors.

Useful queries (Prometheus → Query, or Grafana → Explore):

```promql
sum by (instance) (rate(ecommerce_http_requests_total[1m]))                                   # req/s per instance
histogram_quantile(0.95, sum by (instance, le) (rate(ecommerce_http_request_duration_seconds_bucket[1m])))
sum(rate(ecommerce_http_server_errors_total[1m]))                                             # 5xx/s
rabbitmq_queue_messages_ready{queue="notifications.order-created.email"}                      # queue size
max(ecommerce_outbox_pending_messages)
```

## 4. Dashboard

Grafana opens on **E-commerce: overview** (26 panels, refresh 5 s):

1. **Overview** — UP/DOWN per target, req/s, p95, 5xx in the last 5 min, messages waiting.
2. **Alerts** — timeline (orange = pending, red = firing) and "Firing now".
3. **Requests per instance** — req/s and p50/p95 for app1/app2/app3, slowest routes.
4. **Errors** — 5xx/s per instance, responses by status, 5xx ratio.
5. **Queue** — waiting / in progress per queue, consumers, outbox backlog.
6. **Warehouse** — gRPC calls by method and status, p95.
7. **Logs** — log volume per service and level, and the log lines. Type a
   Correlation ID in the box at the top to follow one request.

## 5. Alerts

Rules are evaluated every 5 s; a rule must stay true for its whole `for:` time
before it fires. Alertmanager only shows the alerts (receiver `ui-only`, nothing
is sent anywhere — agreed scope).

| Alert | Condition | for | Severity |
|---|---|---|---|
| `ServiceDown` | `up == 0` (API instance, RabbitMQ, warehouse, …) | 30s | critical |
| `HighErrorRate` (errors rising) | 5xx > 5 % of requests **and** ≥ 3 per minute | 30s | critical |
| `QueueBacklogHigh` (queue full) | > 10 messages waiting in `notifications.order-created.email` | 30s | warning |
| `QueueHasNoConsumers` | 0 consumers on that queue (workers have no `/metrics` of their own) | 30s | critical |
| `OutboxBacklogHigh` | `max(ecommerce_outbox_pending_messages) > 20` | 1m | warning |

The queue has no `x-max-length`, so "full" means messages piling up that no
worker takes. The threshold (10) suits this project's volume; change it in
`alerts.yml`. Inhibit rule: while `QueueHasNoConsumers` fires, `QueueBacklogHigh`
for the same queue is shown as *suppressed* (same cause, one alert).

Unit tests for the rules (no running stack needed):

```bash
docker run --rm -v "$PWD/docker/prometheus:/p:ro" --entrypoint promtool prom/prometheus:v3.5.0 test rules /p/alerts.test.yml
```

(From Git Bash on Windows prefix with `MSYS_NO_PATHCONV=1` and use `$(pwd -W)`.)
Result: [`evidence/alert-rules-tests.txt`](evidence/alert-rules-tests.txt) — `SUCCESS`.

## 6. How to reproduce the proofs

**Dashboard under load** — the API allows 60 requests/min per user, so raise it
for the run and restore it afterwards (PowerShell, from the project root):

```powershell
$env:API_RATE_LIMIT_PER_MINUTE=100000; docker compose up -d app app2 app3
docker run --rm --network e-commerce_default -v "${PWD}\tests\load:/scripts:ro" -e REQUESTS=5000 -e VUS=40 grafana/k6:0.54.0 run /scripts/distribution.js
Remove-Item Env:API_RATE_LIMIT_PER_MINUTE; docker compose up -d app app2 app3
```

Open the dashboard during the run. Result: 3,118 requests in 2 min (k6's
`maxDuration`), 100 % successful, 1,038 / 1,039 / 1,040 per instance, ~25 req/s,
p95 2.5 s ([`k6-load.txt`](evidence/k6-load.txt), [`01`](evidence/01-dashboard-under-load.png)).

**An alert fires when a service stops**

```bash
docker compose stop warehouse      # place a few orders meanwhile -> 503
# ~45 s: ServiceDown firing; ~55 s: HighErrorRate firing (http://localhost:9093)
docker compose start warehouse     # ServiceDown resolves at once, HighErrorRate ~1 min later

docker compose stop worker1 worker2 worker3   # place > 10 orders
# ~45 s: QueueHasNoConsumers; when > 10 wait: QueueBacklogHigh (suppressed in Alertmanager)
docker compose start worker1 worker2 worker3  # queue drains, everything resolves
```

Recorded runs (one line every ~9 s, Prometheus and Alertmanager state side by side):
[`alert-drill-warehouse.txt`](evidence/alert-drill-warehouse.txt),
[`alert-drill-workers.txt`](evidence/alert-drill-workers.txt). Screenshots:
[`02` Alertmanager](evidence/02-alertmanager-firing.png),
[`03` Prometheus alerts](evidence/03-prometheus-alerts-firing.png),
[`04` dashboard, warehouse down](evidence/04-dashboard-service-down.png),
[`05` dashboard, workers down](evidence/05-dashboard-workers-down.png).

**Trace of one order** — place an order, copy the `X-Correlation-ID` response
header, paste it in the dashboard's *Correlation ID* box. Order 200027:

```
warehouse     Reserve handled
api (app1)    Order placed
outbox-relay  Outbox message published to RabbitMQ
nginx         POST /api/v1/orders 201     (logged when the response ends, 1 s precision)
worker2       Order event processed by the database task and acknowledged
```

[`order-trace.txt`](evidence/order-trace.txt) has the full lines and the five
files on disk that contain the id; [`06`](evidence/06-order-trace-grafana.png) is the same in Grafana.

## 7. Tests

| Suite | Tests |
|---|---|
| `tests/Feature/Requirement6/CorrelationIdTest.php` | new id when none sent; valid id kept, unsafe one replaced; id in the outbox payload, in gRPC metadata, in the AMQP property; worker logs under the message's id and does not keep it |
| `tests/Feature/Requirement6/JsonLogTest.php` | one file per process; one JSON object per line with the id; passwords/tokens/secrets never reach the file |
| `tests/Feature/Requirement6/MetricsTest.php` | counted by route pattern, status, duration; unknown URLs → `unmatched`; 5xx counter starts at 0; `/metrics` and `/up` not counted; outbox gauge; broken metrics store never breaks a request |
| warehouse `tests/test_json_logging.py`, `tests/test_metrics.py` | JSON line with id + redaction; gRPC calls counted and timed |
| `docker/prometheus/alerts.test.yml` | each alert fires after its `for:`, not before; a single error does not fire |

Last full run: PHPUnit 300 passed, 1 failed (old `PerfExplainCommandTest`,
unrelated `--runs` option), 32 opt-in skips run separately (RabbitMQ 5 passed,
warehouse integration 27 passed); Python tests OK.

## 8. Known limits

- Promtail reached end of life in 2026; its replacement is Grafana Alloy. Promtail
  3.5.5 works as configured here.
- Old log lines read for the first time that are more than 3 h old become
  searchable in Loki only after Loki flushes them (≈30 min, or `POST /flush`). Live
  lines are searchable at once. Nothing is lost: lines sent = lines received.
- Nginx's own `error_log` cannot be JSON; it stays plain text (`error.log`).
- `increase()` extrapolates at the edges of the window, so totals shown in
  Grafana are approximate (e.g. ~1,018 vs 997 counted by k6).
- Retention: 7 days in Prometheus and in Loki. Grafana's `admin/admin` and the
  open Loki API are acceptable only because every port is bound to `127.0.0.1`.
