---
paths:
  - "packages/webhooks/**"
---

**Webhooks is shipped and intentionally at-most-once.** It was once considered out of scope ("needs a persisted outbox + retries"), but event-driven delivery **is** stateless when the webhook fires on the request that caused the event. `WebhooksModule::dispatch` is post-response, synchronous, best-effort: a dead endpoint loses the event (`error_log` only). Only the *guaranteed-delivery* variant (outbox + retries) stays dropped. Don't "fix" the missing retries by adding a queue.
