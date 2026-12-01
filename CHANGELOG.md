# Changelog

All notable changes to `arzcode/infinito-onboarding` are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project adheres to [Semantic Versioning](https://semver.org/). Until 1.0.0, minor releases may contain breaking changes.

## [0.2.0] - 2026-12-01

### Added

- Tours can exclude roles: an *Excluded roles* field in the resource, `audience.exclude_roles` and `->exceptRoles()` on the builder. An excluded role wins over an included one, and segments accept it too.
- `->pageUrl()` on the plugin sets the URL **Preview** and **Record steps** open, for apps whose tours run on another host than the panel they are managed in. Without it, those links opened the page on the current host.
- `->recorderLocale()` on the plugin sets the locale record mode shows its interface and edits the steps in, e.g. the author's. It stays the same until the recorder is reopened. Without it, or with a locale missing from the `locales` config, record mode edits the default locale and its interface follows the page. In another locale:
  - Editing a step leaves its default text alone. A missing translation shows the fallback text, which is only saved as a translation if you change it.
  - A new step also gets its text in the default locale, until you translate it.

### Changed

- The route pattern field suggests the pages of every panel that registers the plugin, not only the current panel's.
- `TourResource::roleField()` now takes the field name, as it builds both role fields, and the form sets their labels. If your `TourResource` subclass overrides it, change it to `roleField(string $name)` and use `$name` as the field name: the old signature causes a fatal error.

### Fixed

- Saving in record mode while using a translated locale overwrote the default locale's text with the translation. The recorder now loads and saves the steps in the same locale: the default one, or the one set with `->recorderLocale()`.
- Editing a step in the resource removed the `extra` values the form has no field for, such as the recorder's `score` and `strategy`. They are now kept, except those two when the step's target changes.

## [0.1.1] - 2026-11-30

Run `php artisan filament:assets` after upgrading.

### Changed

- Updated the bundled Driver.js from 1.8 to 1.14.

### Fixed

- Pressing Enter when a tour opened closed it and marked it as dismissed, because the close button had the focus. The Next button now has it, so Enter moves to the next step.

## [0.1.0] - 2026-11-30

First release. Requires PHP 8.3+, Laravel 12 or 13, Filament 5 and Livewire 4.

If you installed the package from `main` before this release: its seven migrations are now a single `create_onboarding_tables` migration. Do not run it on a database that already has the onboarding tables, because it creates them again and fails.

### Added

#### Tours

- Database-managed tours, versioned and shown once per user, tenant and version, with configurable table names.
- Three modes: guided tours (Driver.js, bundled locally), hints (a pulsing beacon next to each target, dismissed one by one) and changelogs (a release notes modal, plus an optional "What's new" topbar button with an unseen badge).
- Tours are selected by active flag, publish date, start / end window, route pattern, audience, tenant and unseen version.
- Audiences by role, permission, user or reusable segment (`segments` config key or `->segment()` on the plugin). `role_enum` turns the *Roles* field into a select of the app's enum cases.
- Step preconditions (`clickFirst()`, `waitFor()`, `dispatchFirst()`) for targets inside modals and tabs, and `advanceOnClick()` to move on when the user clicks the highlighted element.
- Popovers follow their target through Livewire updates and scrolling. Missing targets are retried, then skipped with a console warning.
- Replay: dispatching `infinito-onboarding:replay` in the browser replays the page's guided tour even after it was completed or closed. `TourOverlay::replayableTour()` tells whether the page has one.
- Browser events: `infinito-onboarding:step`, `completed`, `dismissed` and `hint-dismissed`.

#### Authoring

- `->tourTarget('key')` macro on Filament actions, form fields, infolist entries, table columns, navigation items and layout components.
- Optional `TourResource` with drag-and-drop steps and **Preview**, **Reset seen-state**, **Record steps** and **Record a tour** actions. `bulk_actions` turns off bulk delete and row selection, for apps whose locale is not a valid ICU locale.
- Record mode (`?onboarding-record=<key>`): pick elements on the page, write and reorder the steps, preview and save. Each selector gets a robustness score, ↑ / ↓ move to the parent / child element, and leaving with unsaved steps shows a warning.
- Code-first builder (`Tour::define('key')->…->save()`). Saving again updates steps in place by position, so per-step analytics are kept.
- `onboarding:export` and `onboarding:import` commands with a JSON format for moving tours between environments.
- Tour content in several languages, with a tab per locale in the forms and a fallback to the default locale.

#### Multi-tenancy

- Seen-state and analytics are stored per tenant, and a tour can belong to one tenant.
- `->tenant()` on the plugin resolves the tenant in apps without Filament tenancy. `scopeAuthoring: false` keeps authoring central.
- `->tenantOptions()` / `->tenantGroups()` target tours at individual tenants or groups of tenants, also through `->forTenants()` / `->forTenantGroups()` on the builder. Groups accept arrays or collections of tenant ids.
- `connection` config key keeps the onboarding tables on one connection (e.g. the central database) when the app switches database per tenant.

#### Analytics and user data

- Views, steps, completions, dismissals and missing targets are recorded per user, tenant and version. A widget on the tour's edit page shows the completion rate, per-step drop-off and missing selectors.
- `onboarding:prune-events` deletes old events, and `onboarding:forget-user {id}` (or `Support\UserData::forget()`) deletes a user's completions and events.

#### Installation

- `infinito-onboarding:install` and `infinito-onboarding:uninstall` commands.
- English, Spanish and Catalan translations.

### Security

- The resource, preview and record mode are only available to users who pass the plugin's `authorize()` closure. By default that is nobody.
- Step bodies are sanitised before they are rendered as HTML, and popover titles are escaped.
- With tenant-scoped authoring (the default), authors inside a tenant only manage that tenant's tours, and preview by key ignores other tenants' tours.
- Analytics events reported by the browser are rate limited per user and tour (`analytics.max_events_per_minute`, default 60).

[Unreleased]: https://github.com/buzkall/infinito-onboarding/compare/0.2.0...HEAD
[0.2.0]: https://github.com/buzkall/infinito-onboarding/releases/tag/0.2.0
[0.1.1]: https://github.com/buzkall/infinito-onboarding/releases/tag/0.1.1
[0.1.0]: https://github.com/buzkall/infinito-onboarding/releases/tag/0.1.0
