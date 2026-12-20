# Changelog

## 1.3.4-branches.2

- Move the delete action into each repository's name and version panel. The
  confirmation names the selected repository and lets the user choose whether
  to remove its installed files.
- Give each repository header a gray background and highlight it in pink when
  the delete button is hovered or focused. Make Add Repository green and give
  it the full width of the header action area.
- Match the width of the branch selector and Add branch profile button to the
  repository header.
- Shorten the webhook label, expand the URL field and align the copy button
  with the right edge of the branch selector.
- Show webhook setup help when the info button is hovered or focused.

## 1.3.4-branches.1

First public fork release. The installable ZIP and verification files are
available from the GitHub Releases page.

- Saved GitHub branch profiles, active-branch switching and per-branch versions.
- Background metadata, active-branch webhooks and HTTP method compatibility.
- Port upstream PR #97 (detailed update errors and a 10-second notification),
  rendering error messages as text rather than interpreting them as HTML.

- Abort failed or partial staging before replacing installed files. Preserve
  recovery backups and report failed restoration separately; clean staging,
  owned maintenance state and deployment leases in finally blocks.
- Replace the public archive proxy with a server-side WP_Upgrader download hook.
  Provider credentials remain out of package URLs. Retire direct downloads with
  HTTP 410 and replace legacy update URLs during cached update reads.
- Validate archive origins, redirect credential boundaries, paths, symlinks,
  package headers and size limits. Share transport between manual and native
  WordPress updates using private temporary storage.
- Use atomic SQL leases for metadata, deployments and build-tool checks. Retain
  throttling and exact-owner release, including after stale-lease recovery.
- Keep GitLab/Bitbucket update-header reads cache-only as well. Restrict admin
  scripts/settings to administrators and stop logging full package records.
- Preserve PHP 7.4 compatibility without PHP 8-only string functions. Declare
  WordPress 6.1 minimum, avoid early translation of plugin metadata, and refresh
  stored metadata when switching version schemes.
- Identify the fork in WordPress plugin metadata while retaining its directory
  and configuration identifiers.
- Preserve original attribution and bundle third-party JavaScript license notices.
- Update UUID, Babel runtime and Lodash dependencies. Add CI, filesystem-failure,
  archive, HTTP fallback and real WordPress/SQL-concurrency regression coverage.
- Local verification: nine PHP suites, 105 metadata checks, 57 tool checks,
  11 badge checks and HTTP fallback suite passed. Docker integration passed on
  WordPress 6.1.1 / PHP 7.4.33 and WordPress 7.1.3 / PHP 8.2.35, including native
  plugin installation, eight-worker contention and zero-HTTP cache reads.
  Production ZIP integrity, metadata and source equality are checked by the
  release verifier. No deployment or tests on the maintainer's live site.


## Original project history

## 1.3.4
- Fix for a PHP notice "Function _load_textdomain_just_in_time was called incorrectly"

## 1.3.3
- Fix for Bitbucket API changes: [App passwords has been replaced by API tokens](https://bitbucket.org/account/settings/app-passwords/)

## 1.3.2
- Fix for issue #69

## 1.3.1
- Fix for maintenance mode on update error (issue #63)
- Fix for timeout for wp_remote_get package zip (issue #63)
- Fix for `validateDOMNesting` (issue #61)

## 1.3.0
- New feature: Postupdate Hooks (issue #50)
- New feature: If the Plugin/Theme is installed from a directory inside the repository, the directory name will be the Plugin/Theme-directory (issue #46)
- Fix for fullDelete bug
- Fix for invalid/changed repository URLs (issue #49)
- Fix for directory name (issue #48)
- Fix for `register_rest_route was called incorrectly` by [neverything](https://github.com/neverything)
- Fix for `validateDOMNesting` (issue #56)

## 1.2.5
- Fix for dot in repository name

## 1.2.4
- Improvement for .maintenance

## 1.2.3
- Removed possible PHP Notices
- Added .maintenance while updating

## 1.2.2
- Bugfix for gitlab URL parsing

## 1.2.1
- Bugfix for issue #42

## 1.2.0
- improved GitHub, Gitlab and Bitbucket link validation
- added support for GitHub fine-grained personal access tokens
- some text-adjustments

## 1.1.0
- added action `shgi/GitPackages/updatePackage/success`
- added action `shgi/GitPackages/updatePackage/error`
- bugfix: update log did not save prevVersion

## 1.0.0

- out of beta 🎉 
- small fixes and adjustments

## 0.2.2

- added update process for "git installer"
- added permission callback for GET/POST git-packages-update/(?P<slug>\S+)/

## 0.2.1

- added support to update packages directly from the theme/plugin overview
- bugfix: install fails on first try
- bugfix: theme in subfolder

## 0.2.0

- public beta, no changes

## 0.1.1

- added confirmation modal before deletion
- added possibility to keep theme/plugin and only remove git connection
- added update log

## 0.1.0

- stable Beta, no changes

## 0.0.5

- bugfix: UI adjustments if installation fails
- bugfix: copyDir/rename
- bugfix: flush theme cache after new Theme is added
- pushToDeploy URL now also works for POST requests

## 0.0.4

- warning if REST API access is disabled
- overwrite existing packages on install
- fixed a couple of bugs

## 0.0.3

- added support for Plugins or Themes from subdirectories
- fixed "Version: null" bug after install

## 0.0.2

- added support for [Must Use Plugins](https://wordpress.org/support/article/must-use-plugins/)
- improvements for error messages
- added automatic check for plugins and themes
- added multisite support
- improved Auth-Key handling
- delete invalid characters from Auth-Keys
- Bugfix: works now with permalink settings "Plain"

## 0.0.1

- initial release
