# Git Installer — branch profiles

A fork of [Git Installer](https://github.com/nico-martin/git-installer) for
managing deployed development variants of WordPress plugins and themes with saved
GitHub branch profiles. Original project by Nico Martin / Say Hello; fork
maintained by PawDD. Original authorship and the MIT license are preserved.

## The problem it solves

When testing a stable branch, a new feature and a bug fix, developers need to
switch the deployed code without configuring the same repository repeatedly.
This fork adds saved GitHub branch profiles, an active-profile indicator and
per-branch versions to the original project's branch selection. Each profile
uses the same configured plugin or theme directory.

Repository metadata refreshes in the background. Admin pages, menus and update
counters read stored results, including when metadata is absent or expired.
A failed API request preserves saved profiles and the last known versions.
GitHub pushes update only the active branch; they never select another profile.

For servers that reject PUT or DELETE with HTTP 405 or 501, the interface retries
once using POST with a method-override header. Other errors do not trigger retries.

## Status and requirements

The latest public version is available as an installable ZIP on the
[GitHub Releases page](https://github.com/PawDD/git-installer-branches/releases/latest).
This repository is an independently maintained source snapshot of the original
project with subsequent fork changes; it has an independent Git history.

- WordPress 6.1 or newer and PHP 7.4 or newer.
- PHP ZIP extension, HTTPS access to repository providers, and writable temporary
  storage and destination directories.
- Saved profiles are implemented for GitHub. GitLab and Bitbucket retain their
  existing repository installation and update support.
- Composer and npm are optional, required only for explicitly selected build hooks.
- Scheduled metadata refreshes require working WP-Cron. GitHub also refreshes
  through authenticated background requests when opening the plugin page.

## Install or update

1. Download the `git-installer-*.zip` asset from the
   [latest public release](https://github.com/PawDD/git-installer-branches/releases/latest).
   GitHub's automatic source ZIP is not the installable plugin package.
2. Back up the site and try the package on a development or staging WordPress.
3. In WordPress, use **Plugins → Add New → Upload Plugin**. When replacing an
   existing Git Installer, confirm replacement of that plugin. The directory and
   configuration identifiers remain `git-installer`; run one copy at a time.
4. Activate Git Installer and configure the repository provider credentials.
5. Add a repository, select the package subdirectory if needed, then save the
   GitHub branches you want to use as profiles. Use **Switch** to deploy a profile.

Git Installer itself is maintained through manual ZIP updates. Updates of managed
repository packages remain available from its interface and WordPress updates.
No upstream automatic self-update should overwrite this fork.

## Remove a repository

Starting with `1.3.4-branches.2`, click the trash icon next to the repository name
and installed version. The confirmation shows which plugin or theme you selected.
Clear **delete completely** to remove the Git connection and keep the installed
files. Leave it selected to delete the installed files as well.

## Switching and recovery

Profiles replace files in one installation. They do not create parallel sites,
separate plugin instances, or database snapshots. Switching branches does not
restore options or reverse database migrations. Branches reporting the same
version can contain different code; **Switch** remains available for inactive
profiles, while **Update** for the active branch is disabled when its known
version matches the installed version.

Manual deployment stages and checks the complete archive before moving installed
files. A failed replacement attempts to restore the previous directory. If
restoration also fails, the error reports the retained backup directory for
manual recovery. Database changes and post-update build steps are not rolled back.
Selected Composer/npm commands execute code from the repository and should be
used only with repositories you trust.

Downloads are limited to 100 MiB compressed, 512 MiB unpacked and 10,000 ZIP
entries. Archive paths and symbolic links are checked before extraction. A
repository archive must contain one root directory and a valid plugin or theme
header in the selected package directory. Archives are handled in temporary
storage rather than a public download endpoint. Old direct ZIP links return 410;
refresh the WordPress updates screen to obtain current package identifiers.

## Refreshes and webhooks

GitHub branch lists and profile versions refresh through per-repository background
requests when entering the plugin page. A shared 15-second backoff and database
lease prevent repeated requests and overlapping refreshes. Other admin reads can
schedule a deduplicated job when metadata is older than one minute. Requests
scale with repository branch-list pages and saved profiles, not with each admin
render. The update badge currently counts GitHub plugin updates.

Adding a GitHub profile or switching it validates that branch immediately.
GitLab and Bitbucket version reads use cached background metadata as well.
A missing remote branch can be removed as an inactive profile; temporary access
errors preserve configuration and the last known metadata.

Copy the URL from the repository's **Webhook** field to configure push events.
The info icon next to the field explains GitHub setup.
For GitHub, use push events and JSON or form-encoded payloads. Non-push events,
tags, branch deletions and pushes to inactive branches are ignored. The generated
webhook URL contains a deployment key: treat it as a credential. The legacy
webhook mechanism authenticates that key, rather than a GitHub signature.

## Build and verify

Use Node.js 22 for development builds, PHP with ZIP for the regression suites,
and Python 3 for artifact verification:

```sh
npm ci --no-audit --no-fund
npm test
npm run build-release
npm run verify-release
npm run check-publication
```

The verifier checks matching version fields, ZIP integrity, the exact packaged
inventory and byte-for-byte equality with source files. It produces SHA-256 and
file-manifest records next to the ZIP in `releases/`. Source tests, development
notes, local instructions and dependencies are not part of the installable ZIP.

With Docker available, run disposable WordPress integration tests:

```sh
scripts/test-wordpress.sh
SHGI_WP_IMAGE=wordpress:php7.4-apache SHGI_WP_VERSION=6.1.1 scripts/test-wordpress.sh
```

Test passwords are generated at runtime. Containers and their private network
are removed after each run. Repository API responses are synthetic; these tests
exercise WordPress, SQL concurrency and native installation without accessing
private repositories. CI runs regressions, builds, archive verification and the
WordPress integration tests; it does not publish releases or deploy anything.

## Verification and limits

Local checks passed on PHP 7.4 and 8.5, including all nine standalone PHP suites,
105 metadata checks, 57 build-tool checks, 11 admin badge checks the HTTP
method-fallback suite and detailed error/HTML-escaping checks. Docker integration passed on WordPress 6.1.1 / PHP 7.4.33
and WordPress 7.1.3 / PHP 8.2.35. Eight simultaneous SQL workers admitted one
lease owner; eight metadata workers performed one five-request refresh. Real
WordPress reads performed zero HTTP with warm, expired and empty metadata, and
the native updater downloaded and installed the fixture plugin.

These are local and synthetic integration results. Live provider credentials,
additional hosting configurations, multisite and native theme updates have not
been fully verified for this release. The existing build emits bundle-size and
Browserslist warnings. The production dependency audit has no reported
vulnerabilities after dependency updates; this does not cover all development
tooling or establish that the plugin has no security issues.

Issues for this fork belong in
[this repository](https://github.com/PawDD/git-installer-branches/issues).

## Hooks

### Plugin Update action

An action that runs after a successful update.

```php
add_action('shgi/GitPackages/updatePackage/success', function($packageKey, $ref, $prevVersion, $nextVersion){
  // $packageKey: string    = the key of the plugin or theme. Usually the name of the github repo
  // $ref: string           = key of the "refOption" defined in `shgi/UpdateLog/refOptions`
  // $prevVersion: string   = version before the update 
  // $nextVersion: string   = version after the update 
}, 20, 4);
```

An action that runs after a failed update.

```php
add_action('shgi/GitPackages/updatePackage/error', function($packageKey, $ref, $reason){
  // $packageKey: string    = the key of the plugin or theme. Usually the name of the github repo
  // $ref: string           = key of the "refOption" defined in `shgi/UpdateLog/refOptions`
  // $reason: WP_Error      = a reason why the update failed
}, 20, 3);
```

### Must Use Plugin

Activate "Must Use Plugin" support

```php
add_filter('shgi/Repositories/MustUsePlugins', '__return_true');
```

Now you are able to select the target folder for your plugin before the installation.

### Update Referer

Updates are usually done via a REST endpoint:

```text
${REST_API}/git-installer/v1/git-packages-update/${REPOSITORY_SLUG}/?key=${REPOSITORY_SECRET}
```

This endpoint accepts an additional GET parameter called `ref` which is used for logging.

```text
${REST_API}/git-installer/v1/git-packages-update/${REPOSITORY_SLUG}/?key=${REPOSITORY_SECRET}&ref=webhook-update
```

If needed, further refferer values can be added via a filter.

```php
add_filter('shgi/UpdateLog/refOptions', function($refs){
  /**
   * Initial values:
   * [
   *   'install' => __('Install', 'shgi'),
   *   'webhook-update' => __('webhook', 'shgi'),
   *   'update-trigger' => __('update button', 'shgi')
   * ]
   */

  $refs['my-ref'] = 'My custom trigger';
  return $refs;
});
```

### Built-in build-tool availability

Admin rendering reads cached Composer/npm availability and does not execute their
version commands. A single WP-Cron task checks both tools in the background,
with a one-hour cooldown after success or failure and a persistent lease against
overlapping runs. On an empty cache, hook options appear after cron has run and
the page is loaded again. Normal repository installation and updates do not
require these tools unless a corresponding post-update hook is selected.

With no selected hooks, updates perform no build-tool checks. Selected Composer
and npm steps validate only their own manifest/tool immediately before running;
missing tools skip the step and record the outcome in the hook log. Background
failures preserve saved selections. Hook settings require administrator rights.

### Custom Postupdate Hooks

```php
add_filter('shgi/Hooks/PostupdateHooks', function($hooks){
  $hooks['my-custom-hook'] = [
    'title' => 'My Custom Hook',
    'description' => 'Describe what the hook will do',
    'function' => function($package){
      // this function will run after a successfull update
      // $package is the full Package-Object
    },
    'check' => function(){
      // Called during admin rendering: read cached availability only; do not spawn processes or make network requests.
      return true;
    }
  ];
  return $hooks;
});
```

#### Composer
By default, git-installer uses the `composer`-alias to run composer. If your configuration does not support aliases, you can also define a `SHGI_COMPOSER_COMMAND` constant in the `wp-config.php`:
```php
define('SHGI_COMPOSER_COMMAND', '~/bin/composer');
```

## Attribution

Based on Git Installer 1.3.4 by Nico Martin / Say Hello.
The detailed update-error behavior also incorporates the change from
[upstream PR #97](https://github.com/nico-martin/git-installer/pull/97), implemented
here with plain-text error rendering. The upstream comparison was checked against `v1.3.4` and main commit
`7a97748e17dd0819186b3de74fb9ecbdbf9888c7`. This fork is not an official upstream
release. Public releases use the suffix `branches.N` to distinguish them.

See [LICENSE](LICENSE) for the original MIT license and
[THIRD-PARTY-LICENSES.txt](THIRD-PARTY-LICENSES.txt) for bundled JavaScript notices and [CHANGELOG.md](CHANGELOG.md)
for fork changes and original release history.

Before publication, the source snapshot, reachable Git history and installable
ZIP were scanned with Gitleaks 8.30.1 without findings. Local instruction files,
site configuration, provider-specific labels and private commit emails are
excluded from the publication snapshot. CI checks the inventory and scans the
complete history on every run. These checks reduce disclosure risk; they do not
provide an absolute guarantee that no sensitive information exists.
