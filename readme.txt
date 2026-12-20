=== Git Installer — Branch Profiles ===
Contributors: nico_martin, sayhellogmbh
Donate link: https://github.com/sponsors/SayHelloGmbH/
License: MIT
Tags: Git, Github, Gitlab, Bitbucket
Tested up to: 7.1.3
Stable tag: 1.3.4-branches.2
Requires at least: 6.1
Requires PHP: 7.4

Saved GitHub branch profiles for switching deployed variants of WordPress plugins and themes, with background repository metadata refreshes.

== Description ==

This fork of Git Installer adds saved GitHub branch profiles, active-profile
switching and per-branch versions. GitLab and Bitbucket retain their existing
repository installation and update support. Profiles deploy into the same
configured directory and do not create separate environments or restore databases.

Admin pages and update counters use stored metadata. Background refreshes preserve
saved configuration on API failures. GitHub webhooks update only the active branch.
Servers rejecting PUT or DELETE with HTTP 405/501 get one POST override retry.

Downloads run server-side through WordPress. Archives are staged, checked and
limited before deployment, with backup restoration on replacement failure.
The PHP ZIP extension is required. Composer/npm are optional for selected hooks.
Git Installer itself uses manual ZIP updates; managed packages retain updates.

Download the installable ZIP from the public GitHub release. See the repository
README for installation, verification results, webhook credentials and known
limitations:
https://github.com/PawDD/git-installer-branches#readme

Release download:
https://github.com/PawDD/git-installer-branches/releases/latest

== Installation ==

1. Back up the site and test on staging.
2. Upload the built git-installer ZIP using the WordPress plugin installer.
3. Replace an existing Git Installer rather than running another copy alongside it.
4. Configure the provider and repository, then add GitHub branch profiles.

To remove a repository, click the trash icon beside its name and version.
In the confirmation, clear "delete completely" to keep the installed files.
For GitHub webhook setup, copy the URL from the repository's Webhook field.

== Frequently Asked Questions ==

== Screenshots ==

1. Install Themes and Plugins directly from the URL
2. Select a branch and subdirectory from which the package is to be installed.
3. Sit back and watch how everything is happening in the background
4. View pending updates directly in the WordPress overview and update them individually or as a bulk update..
5. .. or update from the plugin settings page

== Changelog ==

[https://github.com/PawDD/git-installer-branches/blob/main/CHANGELOG.md](https://github.com/PawDD/git-installer-branches/blob/main/CHANGELOG.md)
