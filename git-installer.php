<?php

/*
Plugin Name: Git Installer — Branch Profiles
Plugin URI: https://github.com/PawDD/git-installer-branches
Description: Install and update WordPress plugins and themes from Git repositories, with saved GitHub branch profiles.
Author: Nico Martin; fork maintained by PawDD
Author URI: https://nico.dev
Version: 1.3.4-branches.1
Text Domain: shgi
Domain Path: /languages
Requires at least: 6.1
Requires PHP: 7.4
Tested up to: 7.1.3
License: MIT
License URI: https://github.com/nico-martin/git-installer/blob/main/LICENSE
Update URI: false
*/

defined('ABSPATH') or die();

add_action('init', function () {
    load_plugin_textdomain('shgi', false, basename(dirname(__FILE__)) . '/languages');
});

require_once 'src/Helpers.php';
require_once 'src/FsHelpers.php';
require_once 'src/Plugin.php';
require_once 'src/Assets.php';
require_once 'src/Settings.php';
require_once 'src/AdminPage.php';
require_once 'src/Package/Helpers/Log.php';
require_once 'src/Package/Helpers/GitPackageManagement.php';
require_once 'src/Package/UpdateLog.php';
require_once 'src/Package/GitPackages.php';
require_once 'src/Package/provider/Provider.php';
require_once 'src/Package/provider/Github.php';
require_once 'src/Package/provider/Gitlab.php';
require_once 'src/Package/provider/Bitbucket.php';
require_once 'src/Package/Updater.php';
require_once 'src/Package/Ecosystem.php';
require_once 'src/Package/Hooks.php';

function sayhelloGitInstaller(): \SayHello\GitInstaller\Plugin
{
    return SayHello\GitInstaller\Plugin::getInstance(__FILE__);
}

sayhelloGitInstaller()->Assets = new SayHello\GitInstaller\Assets();
sayhelloGitInstaller()->Assets->run();

sayhelloGitInstaller()->Settings = new SayHello\GitInstaller\Settings();
sayhelloGitInstaller()->Settings->run();

sayhelloGitInstaller()->AdminPage = new SayHello\GitInstaller\AdminPage();
sayhelloGitInstaller()->AdminPage->run();

sayhelloGitInstaller()->UpdateLog = new SayHello\GitInstaller\Package\UpdateLog();
sayhelloGitInstaller()->UpdateLog->run();

sayhelloGitInstaller()->GitPackages = new SayHello\GitInstaller\Package\GitPackages();
sayhelloGitInstaller()->GitPackages->run();

sayhelloGitInstaller()->Updater = new SayHello\GitInstaller\Package\Updater();
sayhelloGitInstaller()->Updater->run();

sayhelloGitInstaller()->Ecosystem = new SayHello\GitInstaller\Package\Ecosystem();
sayhelloGitInstaller()->Ecosystem->run();

sayhelloGitInstaller()->Hooks = new SayHello\GitInstaller\Package\Hooks();
sayhelloGitInstaller()->Hooks->run();

// This locally patched build is maintained manually. Repository package
// updates remain enabled, but Git Installer itself is updated manually.
add_filter('site_transient_update_plugins', function ($updates) {
    if (is_object($updates) && isset($updates->response)) {
        unset($updates->response[plugin_basename(__FILE__)]);
    }
    return $updates;
}, PHP_INT_MAX);
