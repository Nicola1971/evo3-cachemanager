# Evo3CacheManager
**A fast site for the first visitor too.** Evo3CacheManager creates the page cache of your Evolution CMS site before anyone asks for it. One zip for 3.x 3.5.x (PHP 8.1+).

**more info and instructions:** https://www.tattoocms.it/extras/plugins/evo3cachemanager.html

## Features
- **Create the cache when you want**: one click on the dashboard widget, and a progress bar shows the pages going into cache.
- **Create the cache on logout**: finish your work, log out, and the missing pages are cached in background. The result is written in the System Events log.
- **Always know where you are**: the widget shows how many pages are in cache, and which ones were skipped and why.
- **Clear the cache** from the same widget.
- **You choose who sees the widget**: everyone, administrators only, one role, one user, or nobody. Hidden, the cache on logout still works.
- **Speaks 8 languages**: English, Italian, German, Spanish, French, Dutch, Russian and Ukrainian.

Install the zip with **Extras**.

Based on evoCacheManager by https://github.com/wlatt1991

## 1.2.3
- Fixed the cache on logout on sites updated from 3.1 CE to 3.5, where the logout event is missing.
- If the background request cannot start, the pages are cached by the logout request itself, after the answer has been sent.
- The result of each cache on logout is written in the System Events log.

## 1.2.2
- The cache cannot be created while the site is offline, because visitors get an error 503: the widget now says so.

## 1.2.1
- Pages that cannot be cached no longer block the others, and are listed with the reason.
- The percentage only counts pages that are really in cache.

## 1.2.0
- Works on Evolution CMS 3.5 too, which blocks direct requests to the `.php` files in `assets/`.

## 1.1.1
- New `Hidden` value for **Show widget for**: no widget on the dashboard, the cache on logout still works.

## 1.1.0
- New option: create the cache on manager logout.
- Added Dutch, French, German, Spanish and Ukrainian.

## 1.0.1
- Fixed the 404 on `ajaxevocachemanager.php`: the files are now in `assets/plugins/evo3cachemanager/`, where the plugin looks for them.
- The other dashboard widgets no longer disappear when no other plugin adds a widget.
- The cache is now created on local https sites with a self-signed certificate too.
