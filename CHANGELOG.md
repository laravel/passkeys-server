# Changelog

All notable changes to this project will be documented in this file.

## v0.3.1 - 2026-12-18

### What's Changed

* Bump peter-evans/create-pull-request from 8.1.1 to 8.1.2 in the github-actions group by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/passkeys-server/pull/47
* Bump peter-evans/create-pull-request from 8.1.2 to 8.1.3 in the github-actions group by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/passkeys-server/pull/48
* Make leftover hardcoded validation messages translatable by [@chippisc](https://github.com/chippisc) in https://github.com/laravel/passkeys-server/pull/53
* Stop passing the deprecated relying party name to webauthn-lib by [@robert-stanciu](https://github.com/robert-stanciu) in https://github.com/laravel/passkeys-server/pull/54
* Fix 422 Unprocessable Content when registering passkeys with `FormRequest::failOnUnknownFields()` by [@ricardosoares09](https://github.com/ricardosoares09) in https://github.com/laravel/passkeys-server/pull/29
* Add validation tests at the controller layer by [@chippisc](https://github.com/chippisc) in https://github.com/laravel/passkeys-server/pull/49
* Return a validation error when a passkey registration fails verification by [@abkrim](https://github.com/abkrim) in https://github.com/laravel/passkeys-server/pull/51
* feat: override allowed_origins config with a callback by [@alec-superfile](https://github.com/alec-superfile) in https://github.com/laravel/passkeys-server/pull/55

### New Contributors

* [@chippisc](https://github.com/chippisc) made their first contribution in https://github.com/laravel/passkeys-server/pull/53
* [@robert-stanciu](https://github.com/robert-stanciu) made their first contribution in https://github.com/laravel/passkeys-server/pull/54
* [@ricardosoares09](https://github.com/ricardosoares09) made their first contribution in https://github.com/laravel/passkeys-server/pull/29
* [@abkrim](https://github.com/abkrim) made their first contribution in https://github.com/laravel/passkeys-server/pull/51
* [@alec-superfile](https://github.com/alec-superfile) made their first contribution in https://github.com/laravel/passkeys-server/pull/55

**Full Changelog**: https://github.com/laravel/passkeys-server/compare/v0.3.0...v0.3.1

## v0.3.0 - 2026-11-10

### What's Changed

* GitHub Actions hardening by [@nunomaduro](https://github.com/nunomaduro) in https://github.com/laravel/passkeys-server/pull/30
* Add Dependabot cooldown of 5 days by [@nunomaduro](https://github.com/nunomaduro) in https://github.com/laravel/passkeys-server/pull/31
* Enable Dependabot auto-merge by [@nunomaduro](https://github.com/nunomaduro) in https://github.com/laravel/passkeys-server/pull/33
* Bump shivammathur/setup-php from 2.37.0 to 2.37.1 in the github-actions group by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/passkeys-server/pull/32
* Update AAGUID list by [@github-actions](https://github.com/github-actions)\[bot\] in https://github.com/laravel/passkeys-server/pull/28
* Bump actions/checkout from 6.0.2 to 6.0.3 in the github-actions group by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/passkeys-server/pull/35
* Bump shivammathur/setup-php from 2.37.1 to 2.37.2 in the github-actions group by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/passkeys-server/pull/36
* Bump the github-actions group across 1 directory with 2 updates by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/passkeys-server/pull/38
* Bump actions/checkout from 7.0.0 to 7.0.1 in the github-actions group by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/passkeys-server/pull/40
* Remove security policy in favor of the org-wide default by [@pushpak1300](https://github.com/pushpak1300) in https://github.com/laravel/passkeys-server/pull/43
* Bump shivammathur/setup-php from 2.37.2 to 2.40.0 in the github-actions group by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/passkeys-server/pull/44
* Drop Laravel 11 by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/passkeys-server/pull/45
* Add password manager icons by [@adrum](https://github.com/adrum) in https://github.com/laravel/passkeys-server/pull/17
* Fix passkey logins failing on iOS Safari due to binary user handles by [@alireza-aminzadeh](https://github.com/alireza-aminzadeh) in https://github.com/laravel/passkeys-server/pull/42
* PHPStan fix by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/passkeys-server/pull/46
* Add translations by [@benbjurstrom](https://github.com/benbjurstrom) in https://github.com/laravel/passkeys-server/pull/27

### New Contributors

* [@nunomaduro](https://github.com/nunomaduro) made their first contribution in https://github.com/laravel/passkeys-server/pull/30
* [@dependabot](https://github.com/dependabot)\[bot\] made their first contribution in https://github.com/laravel/passkeys-server/pull/32
* [@pushpak1300](https://github.com/pushpak1300) made their first contribution in https://github.com/laravel/passkeys-server/pull/43
* [@adrum](https://github.com/adrum) made their first contribution in https://github.com/laravel/passkeys-server/pull/17
* [@alireza-aminzadeh](https://github.com/alireza-aminzadeh) made their first contribution in https://github.com/laravel/passkeys-server/pull/42

**Full Changelog**: https://github.com/laravel/passkeys-server/compare/v0.2.1...v0.3.0

## v0.2.1 - 2026-05-18

### What's Changed

* Omit null values from options by [@benbjurstrom](https://github.com/benbjurstrom) in https://github.com/laravel/passkeys-server/pull/24

**Full Changelog**: https://github.com/laravel/passkeys-server/compare/v0.2.0...v0.2.1

## v0.2.0 - 2026-05-14

### What's Changed

* Configurable passkey management middleware  by [@benbjurstrom](https://github.com/benbjurstrom) in https://github.com/laravel/passkeys-server/pull/16
* Add database transaction and pessimistic locking to passkey verification by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/passkeys-server/pull/15
* Pin GitHub Actions to commit SHAs and add Dependabot config by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/passkeys-server/pull/21
* Webauthn-lib v5.3 upgrade by [@eshimischi](https://github.com/eshimischi) in https://github.com/laravel/passkeys-server/pull/20
* Fix custom passkey model route bindings by [@benbjurstrom](https://github.com/benbjurstrom) in https://github.com/laravel/passkeys-server/pull/14
* Fix passkey user relation with custom user keys by [@benbjurstrom](https://github.com/benbjurstrom) in https://github.com/laravel/passkeys-server/pull/23

### New Contributors

* [@eshimischi](https://github.com/eshimischi) made their first contribution in https://github.com/laravel/passkeys-server/pull/20

**Full Changelog**: https://github.com/laravel/passkeys-server/compare/v0.1.0...v0.2.0
