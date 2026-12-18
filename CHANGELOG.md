# Webficial_LauncherAdvanced change history

## 2.2.0 · Magento release · 2026-12-18

- Port Mage-OS Launcher 1.0.0 shared improvements to Magento Advanced 2.2.2; retain Advanced's Composer/module identifiers, configuration keys, ACLs and personal preferences.
- Use a separate, native OpenSearch-backed admin product/category index by default. Independent enable switches, fuzzy and prefix matching, multi-search, live verification, scheduled MView updates, and safe alias publication.
- Add Commerce current-version catalog and CMS reads, safe MView subscription adaptation, and bounded campaign reconciliation. Keep the conservative Commerce AdminGws access gate.
- Use native Adobe Commerce RMA (Enterprise/Cloud) with its own table, edit route, runtime-derived ACL, automatic or explicit search, and ACL-controlled related results. Hide it on Open Source if absent.
- Retain bounded database sales/identifier lookup and optional sales email/tracking indexes (disabled by default for fresh installs). Retire the SQL catalog name lookup tables and flags.
- Preserve menu priority, full config path search, category breadcrumbs, keyboard-first automatic search and guest-order email.
- Compact, independently scrolling favorites and recent destinations, consistent 640px maximum popup width and fully rounded modal corners.
- Add Commerce-specific regression checks and upgrade/installation documentation. Live Commerce installation and load tests remain deployment acceptance steps.
- Version 2.2.0 is intentionally lower than the prior 2.2.2 release; use an explicit Composer version constraint.

