# Changelog

All notable changes to Decoupled Router are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Unreleased

### Added

- [#3597117](https://www.drupal.org/project/decoupled_router/issues/3597117):
  Drupal 12 support.
- [#3111456](https://www.drupal.org/project/decoupled_router/issues/3111456):
  When the path has a language prefix and the entity is in that language,
  the `entity` object includes the `langcode`. The `jsonapi.individual`
  URL is built in the language of the resolved translation.
- [#3342618](https://www.drupal.org/project/decoupled_router/issues/3342618):
  A `resourceVersion` query parameter on `/router/translate-path` is now
  resolved. The `label` and the `jsonapi.individual` URL describe the
  revision that `rel:working-copy`, `rel:latest-version` or `id:N` asks
  for, and the URL carries the parameter. A pending revision needs the
  same access JSON:API requires. An `id:N` that belongs to another entity
  is ignored rather than refused: the default revision is described and
  the parameter is left off the link. Crediting murz, goodmood, kovalski.1298,
  kiseleva.t and schirumamilla.
- [#3611686](https://git.drupalcode.org/project/decoupled_router/-/work_items/3611686):
  The `langCode` query parameter reads a path with no language prefix in
  the language it names, in place of the language of the translate-path
  request. Without `includeFallback=1` an entity with no translation in
  that language is a `404`, and with it the entity resolves through the
  language fallback. An unknown `langCode`, or one that contradicts the
  path prefix, is a `422`. An alias has to exist in the language
  `langCode` names, so the answer is the same from every translate-path
  endpoint. With `resourceVersion`, the translation is looked for in the
  revision that parameter names. For translatable content, the `entity`
  object includes the `langcode` of the translation described when that
  language has a path prefix.

### Fixed

- [#3111456](https://www.drupal.org/project/decoupled_router/issues/3111456):
  Paths in a language other than the default now resolve. When the path
  has a language prefix, or the URL negotiation method reports a language
  for it, such as by domain, aliases, redirects, the translation and the
  home path check all use that language. The reported
  `resolved` URL keeps the prefix. A path without a language still resolves
  in the language of the translate-path request, as before. Crediting
  chandu7929, oknate, bojan_dev, budalokko, serg.linkin, jsmakk, vhin0210
  and yahyaalhamad. Also resolves
  [#3328770](https://www.drupal.org/project/decoupled_router/issues/3328770).
- [#3611690](https://git.drupalcode.org/project/decoupled_router/-/work_items/3611690):
  On a site that negotiates the language by domain, a redirect to a page of
  the site is no longer reported as external. The target is routed, so the
  response has the `entity` and `jsonapi` data, and it is read in the
  language of its own domain. A redirect to another site is still external.
- [#3611691](https://git.drupalcode.org/project/decoupled_router/-/work_items/3611691):
  A path with the prefix of one language and an alias of another, such as
  `/de/hello-world` for an English alias, is a `404` from every
  translate-path endpoint, as it is in Drupal. Before, it resolved when
  the alias was in the language of the translate-path request. A frontend
  that links a prefix to an alias of another language gets a `404` after
  updating.
- A published translation of an unpublished entity is no longer denied. The
  translation is selected before the access check.
- On a site where every language has a prefix, the Redirect module no longer
  answers `/router/translate-path` with a 301 to the prefixed form.

### Changed

- [#3597117](https://www.drupal.org/project/decoupled_router/issues/3597117):
  Requires Drupal 10.3 or later.
- [#3611686](https://git.drupalcode.org/project/decoupled_router/-/work_items/3611686):
  A path with a language prefix that resolves to a config entity, such as
  a contact form, reports the `label` with the config overrides of that
  language. Before, the `label` was in the language of the translate-path
  request.
- An entity with no translation in the requested language resolves to the
  URL in its own language, the same URL core links to. Before, a redirect
  followed on a language-prefixed translate-path request could resolve to
  the URL in the request language.
- [#3342618](https://www.drupal.org/project/decoupled_router/issues/3342618):
  A path that loads a revision other than the default one, such as
  `/node/N/latest`, now needs the access JSON:API requires for that
  revision. Without `view all revisions` it returns a 403, where it
  returned a 200 before. With no `resourceVersion` on the request, the
  `jsonapi.individual` URL for such a path carries `resourceVersion=id:N`
  for the revision the path loaded.

## 2.0.7 (2026-08-19)

### Fixed

- [#3166364](https://www.drupal.org/project/decoupled_router/issues/3166364):
  Replaced the dead `hook_path_insert()`/`hook_path_update()`/
  `hook_path_delete()` implementations with path alias entity hooks, fixing
  the fatal error when a node's alias changed. Also resolves the long-open
  duplicate
  [#3111719](https://www.drupal.org/project/decoupled_router/issues/3111719).
- [#3611685](https://www.drupal.org/project/decoupled_router/issues/3611685):
  Caught `RedirectLoopException` from the Redirect module's repository, so a
  redirect loop no longer causes a 500 response. Crediting cruno.
- [#3411402](https://www.drupal.org/project/decoupled_router/issues/3411402):
  Resolved JSON:API route matches to the entity UUID form of the URL. The
  2.0.6 refactor always passed the entity ID, which the JSON:API parameter
  converter rejects, so the `resolved` URL for a JSON:API individual path
  was a 404. Crediting thomasdik and ankitv18.
- [#3397122](https://www.drupal.org/project/decoupled_router/issues/3397122):
  Stripped the query string and fragment from the path before the router
  match, making the bare-path match explicit instead of relying on router
  internals. Both are still preserved in the resolved URL. Crediting
  vhin0210.

### Changed

- Applied drupal-extension-scaffold v4.17.0 with GitLab CI stability fixes
  for the shared runner, expanded automated test coverage across the module,
  and cleaned up the triage queue: verified and closed
  [#3355984](https://www.drupal.org/project/decoupled_router/issues/3355984),
  [#3303226](https://www.drupal.org/project/decoupled_router/issues/3303226),
  [#3491897](https://www.drupal.org/project/decoupled_router/issues/3491897),
  [#3283966](https://www.drupal.org/project/decoupled_router/issues/3283966)
  and
  [#3495182](https://www.drupal.org/project/decoupled_router/issues/3495182)
  against the current code.

## 2.0.6 (2025-09-08)

### Added

- [#3543536](https://www.drupal.org/project/decoupled_router/issues/3543536):
  Responses can resolve to relative URLs via the new
  `absolute_resolved_urls` setting.
- [#3543596](https://www.drupal.org/project/decoupled_router/issues/3543596):
  Redirects to non-content-entity paths are reported instead of dropped.

### Fixed

- [#3525939](https://www.drupal.org/project/decoupled_router/issues/3525939):
  Redirect matching delegated to the Redirect module's own
  `RedirectRepository`, replacing the hand-built entity query.
- [#3544914](https://www.drupal.org/project/decoupled_router/issues/3544914)
  and
  [#3545398](https://www.drupal.org/project/decoupled_router/issues/3545398):
  Query strings and fragments are preserved through path translation and
  redirect resolution, per RFC 7231.
- [#3543594](https://www.drupal.org/project/decoupled_router/issues/3543594):
  Redirects to URLs with query strings work with redirect query passthrough
  enabled.
- [#3116487](https://www.drupal.org/project/decoupled_router/issues/3116487):
  Entity canonical URLs can be generated by passing the entity UUID.
- [#3543879](https://www.drupal.org/project/decoupled_router/issues/3543879):
  The redirect integration services are registered conditionally.

### Changed

- [#3529124](https://www.drupal.org/project/decoupled_router/issues/3529124):
  Dropped Drupal 9 support; requires Drupal 10.1 or 11.
- [#3544876](https://www.drupal.org/project/decoupled_router/issues/3544876):
  Added a Composer conflict against Redirect versions below 1.12.

## Earlier releases

- 2.0.5 (2024-07-10), 2.0.4 (2022-11-30), 2.0.3 (2021-09-18),
  2.0.2 (2020-12-18), 2.0.1 (2020-09-20), and the 8.x-1.x series: see the
  [release notes on Drupal.org](https://www.drupal.org/project/decoupled_router/releases).
