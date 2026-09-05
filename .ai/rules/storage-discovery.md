---
paths:
  - 'app/Services/StorageDiscovery/**'
---

# Storage Discovery

## Storage discovery: facts only, mount_path vs host_path split, tmpfs skip
Storage discovery parsers only turn raw host output into facts — they never judge. No data_nature/tier/policy anywhere under StorageDiscovery/. mount_path = container destination (what Phase 2 curated rules match), host_path = host-side volume/bind Source for du/find; tmpfs mounts have host_path null and are skipped by Steps 2-3. Require the parenthesized find form (-type d \( -name cache -o -name .cache -o -name tmp \)) - the un-parenthesized -o drops the type filter.

## Stale marking and app-disambiguated upsert key
StorageItems are keyed (server_id, application_id, mount_path), never (server_id, mount_path) alone — two containers can share a destination path backed by different volumes, and collapsing them is the documented upstream bug. Rows absent from the latest docker inspect set are soft-marked is_stale = true (never deleted); reappearance un-stales. A failed docker ps stales nothing.
