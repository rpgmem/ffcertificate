# Deployment notes

Operational hardening notes for self-hosted Free Form Certificate installs.
These are **deploy-time server config**, not plugin settings — the plugin
cannot apply them for you.

## Protecting the CSV export temp directory on nginx

Batched CSV exports (submissions, appointments, reregistration, public forms,
url-shortener, activity-log, audience-bookings) stage a **temporary file that
may contain decrypted PII** under:

```
wp-content/uploads/ffc-tmp/
```

The file is short-lived (unlinked right after download, and any abandoned job is
reclaimed by a daily cleanup cron), has a random-UUID name, and the plugin drops
an Apache `.htaccess` with `Deny from all` into that directory automatically.

**`.htaccess` is Apache-only.** On **nginx** it is ignored, so the directory
would be web-reachable while a job is mid-flight. Deny it at the server block:

```nginx
# Block direct web access to the FFC export temp dir (holds decrypted PII
# for the lifetime of an export job). Apache uses the plugin's .htaccess;
# nginx needs this explicit rule.
location ^~ /wp-content/uploads/ffc-tmp/ {
    deny all;
    return 404;
}
```

Add it inside the `server { … }` block for the site and reload nginx
(`nginx -t && systemctl reload nginx`). Equivalent hardening: keep
`wp-content/uploads` non-executable and ensure that path is unreadable over HTTP.

If you cannot edit the server block (managed hosting), prefer keeping the
audit-log export — which is **synchronous and never touches disk** — and confirm
with your host that `wp-content/uploads/ffc-tmp/` is not directly served.

> The same directory on **Apache** needs no action: the bundled `.htaccess`
> already denies it.

## Terminal request nonces

Each signed request from a check-in terminal spends a single-use nonce (#3272).
Without a persistent object cache, the plugin keeps it as an empty file named
by a hash under:

```
wp-content/uploads/ffc-terminal-nonces/<bucket>/
```

A bucket covers five minutes, and the first request of a new one deletes the
buckets older than the replay window, so the directory holds about fifteen
minutes of files: a few hundred for a handful of terminals, a few thousand at
the peak of a busy entrance. The files are empty, so serving them would reveal
nothing, but the same nginx rule as above keeps the directory from being listed:

```nginx
location ^~ /wp-content/uploads/ffc-terminal-nonces/ {
    deny all;
    return 404;
}
```

**With a persistent object cache** (Redis, Memcached) the nonces go there instead
and the directory is never made. **Behind a load balancer** whose machines do
not share `wp-content/uploads` and have no shared object cache, a replay sent
to another machine than the original is not refused: give the machines a shared
object cache.
