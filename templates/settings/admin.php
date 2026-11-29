<?php

use OCP\Util;

$appId = OCA\Keepiq\AppInfo\Application::APP_ID;
// Shared chunks must load before the entry — settings expects the same
// shared Vue / @nextcloud/vue / @conduction/nextcloud-vue baseline as
// the main entry. See webpack.config.js `splitChunks.cacheGroups`.
// The library stylesheet (css/nextcloud-vue.css, copied by webpack's
// LibraryStylesheetCopy): the bundles do not inline it, so without this link
// the shell's board look and the underline tab strip draw as unstyled buttons
// (admin-settings-tabs).
Util::addStyle($appId, 'nextcloud-vue');
Util::addScript($appId, $appId . '-shared-vendor');
Util::addScript($appId, $appId . '-shared-nc-vue');
Util::addScript($appId, $appId . '-settings');
// One mount element per admin area (admin-scoped-roles D3): Nextcloud renders
// this template once for every area the viewer holds. The bundle mounts the
// page once, on the first held area's element, with a tab per held area
// (hydra admin-settings-tabs row 16); the other elements stay empty. The
// bundle is added once however often it is requested.
?>
<div id="keepiq-settings-<?php p($_['area'] ?? 'general'); ?>"></div>
