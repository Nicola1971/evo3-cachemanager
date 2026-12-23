//<?php
/**
 * Evo3CacheManager
 *
 * Creates the site cache on manager logout and from an optional dashboard widget
 *
 * @category    plugin
 * @version     1.2.3
 * @license     http://www.gnu.org/copyleft/gpl.html GNU Public License (GPL)
 * @package     evolution
 * @author      Wlatt (wlatt1991@yandex.ru), Updated by Nicola
 * @internal    @events OnManagerPageInit,OnManagerWelcomeHome,OnPageNotFound
 * @internal    @modx_category Cache Management
 * @internal    @properties  &position=Position on dashboard;text;2 &width=Widget width (12 or 6);text;12 &part=Number of requests at a time;text;5 &wdgVisibility=Show widget for:;menu;All,AdminOnly,AdminExcluded,ThisRoleOnly,ThisUserOnly,Hidden;All &ThisRole=Run only for this role:;string;;;(role id) &ThisUser=Run only for this user:;string;;;(username) &cacheOnLogout=Create the cache on manager logout:;menu;No,Yes;No
 * @internal    @installset base
 * @internal    @disabled 0
 */

require MODX_BASE_PATH . 'assets/plugins/evo3cachemanager/evo3cachemanager.php';
