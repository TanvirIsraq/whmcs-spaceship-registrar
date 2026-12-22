# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.2.4] - 2026-12-22

### Added
- **Module Version Reporting**: `whmcs.json` now declares the module version, so the Topeta Helper page shows the installed version instead of "unknown".
- **Release Guard**: The release workflow now fails if the release tag does not match the version in `whmcs.json`.

### Fixed
- **Domain Search Error Handling**: `CheckAvailability` now returns `['error' => message]` on API errors instead of calling the non-existent `ResultsList::setError()`, which caused a fatal "Call to undefined method" during domain searches on WHMCS 9.x.
- **Domain Search**: Availability checks now read Spaceship's documented `domains` / `result` answer; earlier versions showed no results. Domains are sent in batches of 20, and multi-part endings such as `.co.uk` are split correctly.
- **Premium Domains in Search**: A premium name is never offered at the standard price. Without an active licence, with WHMCS premium domains turned off, or when Spaceship gives no registration price for it, it shows as unavailable.
- **Premium Pricing**: Premium prices are set with the WHMCS 9 `setPremiumCostPricing()` call, and an empty `premiumPricing` list no longer marks a name as premium (Pro Version)
- **Registration**: The registration request uses only documented fields. Nameservers are set after registration with the nameserver update call; if Spaceship is still processing the order, they are applied by the next domain sync.
- **Renewal**: Renewals send the required current expiration date.
- **Transfers**: Transfer requests send the required privacy setting and no longer send an undocumented `years` field.
- **Contact Updates**: Contact changes are saved with `PUT /contacts` and the same clean-up as registrations.
- **Contact Formatting**: Postal codes keep their letters (UK, Canada), accented letters are converted to plain ASCII (also on servers without the PHP `intl` extension), state codes are sent as state names, and phone numbers are sent as `+CC.NUMBER`.
- **ID Protection Status**: Read from `privacyProtection.level`, so active protection no longer shows as off.
- **DNS Records**: MX, CNAME and TXT values now show in WHMCS. Saving adds new records first and then deletes removed ones, and an edited CNAME is sent with Spaceship's `force` option so it does not conflict with the old one; SRV, CAA and system records are never changed.
- **Nameserver Changes After Registration**: Nameservers saved by the customer are no longer replaced by the ones from a registration that was still pending.
- **API Errors**: Validation errors now include Spaceship's per-field details, and the User-Agent reports the current module version.
- **Module Log**: Error entries mask the API key, API secret and transfer code.

### Changed
- **Test Mode**: Has no effect; Spaceship has no public sandbox, so the setting no longer points to a host that does not exist.

## [2.2.3] - 2026-03-16

### Changed
- **Product Transfer**: This module has been officially transferred to **Topeta**. License activation is now processed via [my.topeta.com](https://my.topeta.com).

### Fixed
- **Workflow Obfuscation Pathing**: Fixed a critical bug in `release.yml` that caused the obfuscated output to be silently ignored during packaging.
- **Free Version Upgrade Link**: Fixed an outdated link pointing to the old decommissioned store (product 402 → 424).
- **Licensing Resilience**: The module optimally relies on server-side redirects at `my.jobfew.com` (0 code changes required for existing installations).
- **Support Ecosystem**: Updated support email (`support@topeta.com`) and updated internal store references.

## [2.2.2] - 2026-03-03

### Fixed
- **API Endpoint Accuracy**: Reverted the domain registration endpoint back to the explicitly required `/v1/domains/{domain}` to comply with Spaceship proxy architecture.
- **Contact Data Formatting**: Sanitized all outbound contact details (trimmed spaces, filtered missing optional fields) to stop `422 Unprocessable Entity` formatting errors, and implemented rigorous fallbacks for required missing fields (like phone numbers).
- **Privacy Protection (WHOIS) Spec**: Fixed a missing data error by actively dispatching the explicitly required `privacyProtection.level` (evaluating to 'high' or 'public') and `privacyProtection.userConsent` boolean configurations.
- **Improved HTTP Methods**: Altered the Contact Create API method from `POST` to the strictly enforced `PUT` endpoint.

## [2.2.1] - 2026-02-23

### Fixed
- **PHP 8.4 & Namespace Compatibility**: Resolved critical "Class Not Found" errors by standardizing on fully qualified `\WHMCS\Database\Capsule`.
- **Surgical Obfuscation**: Implemented a "Safe-Logic" boundary in the release pipeline. Interface files (`spaceship.php`, `Config.php`) are now excluded from scrambling to ensure WHMCS hooks function correctly.
- **PRO Badge & Status UI**: Restored missing licensing UI components in the module settings page.
- **TLD Sync Resilience**: Fixed variable scrambling that prevented the pricing feed from being correctly indexed.

### Added
- **Production-Build Standards**: Integrated comprehensive release scrubbing to remove development artifacts from the distributed ZIP.
- **Framework Hardening**: Full compatibility verified with JobFew Helper v1.0.0.

## [2.2.0] - 2026-02-21

### Changed
- **Framework Migration (Pro Version)**: Migrated licensing and bridge logic to the centralized **JobFew Helper** framework for improved stability and management.
- **TLD Sync Fix (Pro Version)**: Improved compatibility for TLD synchronization across different WHMCS versions.
- **Live-Only Pricing Mandate (Pro Version)**: Fully transitioned to a live-relay pricing model, ensuring users always see the most accurate TLD costs.

## [2.1.1] - 2026-02-20

### Added
- **Persistent Database Cache**: Replaced in-memory caching with a database-backed system.
- **Auto-Initialization**: Added `spaceship_activate` hook for cache table setup.

### Fixed
- **Privacy Toggle (ID Protection)**: Implemented official `privacyLevel` and `userConsent` spec.
- **DNS Record Management**: Standardized on `PUT` requests with `items` wrapper.

## [2.0.0] - 2026-02-19

### Added
- **Smart Rate-Limit Protection**: Initial global in-memory caching engine.
- **Account Balance Display**: Support for viewing wallet balance in WHMCS settings.
