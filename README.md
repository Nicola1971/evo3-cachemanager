# Evo3CacheManager
Dashboard widget to generate the site cache, for Evolution CMS 3.1 Community Edition (PHP 8.1+).

It shows how many cacheable pages are already cached, and lets you create or clear the cache from the manager dashboard.

Install the zip with **Extras**.

Based on evoCacheManager by https://github.com/wlatt1991

## Options
- **Position / width** of the widget on the dashboard.
- **Number of requests at a time**: pages cached at each step.
- **Show widget for**: everyone, administrators only, everyone except administrators, one role or one user.
- **Create the cache on manager logout** (default: `No`).

## Create the cache on logout
When a manager user logs out, the pages that are not cached yet are cached in background, one at a time. The logout does not wait for it.

- Pages already in cache are left as they are.
- Nothing happens if the site cache is disabled or the site is offline, or when a web user logs out from the site.
- It needs the PHP cURL extension, and the server must be able to open its own site URL. If it can't, a warning is written to the System Events log.

## Languages
English, Italian, German, Spanish, French, Dutch, Russian, Ukrainian.

## 1.1.0
- New option: create the cache on manager logout.
- Added Dutch, French, German, Spanish and Ukrainian.

## 1.0.1
- Fixed the 404 on `ajaxevocachemanager.php`: the files are now in `assets/plugins/evo3cachemanager/`, where the plugin looks for them.
- The other dashboard widgets no longer disappear when no other plugin adds a widget.
- The cache is now created on local https sites with a self-signed certificate too.
