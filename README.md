# Decoupled Router

[![Pipeline](https://git.drupalcode.org/project/decoupled_router/badges/2.x/pipeline.svg)](https://git.drupalcode.org/project/decoupled_router/-/pipelines)
[![Test](https://github.com/Decipher/decoupled_router/actions/workflows/test.yml/badge.svg?branch=2.x)](https://github.com/Decipher/decoupled_router/actions/workflows/test.yml?query=branch%3A2.x)
[![Coverage](https://codecov.io/gh/Decipher/decoupled_router/branch/2.x/graph/badge.svg)](https://codecov.io/gh/Decipher/decoupled_router/branch/2.x)

Handles the awkwardness of routing in decoupled architectures. It exposes a
`/router/translate-path` endpoint that receives a front-end path and
resolves it to an entity, following as many redirects and URL aliases as
necessary. A request for `/recipes/four-hour-stewed-lamb` might follow a
redirect down to
`/recipes/4-hour-lamb-stew`, then resolve that URL alias to `node:1`. The
response includes the matching JSON:API resource, entity data, the full
redirect chain, and whether the path is the site's home path, all in a
single request, giving the editor full control over which paths are
available in the consumer application without the frontend needing to
know Drupal's routing internals.

Combined with the [Subrequests](https://www.drupal.org/project/subrequests)
module, this path translation can be bundled into the same request as the
resulting entity fetch, avoiding an extra network round-trip.

For a full description of the module, visit the
[project page](https://www.drupal.org/project/decoupled_router).

Submit bug reports and feature suggestions, or track changes in the
[issue queue](https://www.drupal.org/project/issues/decoupled_router).

## Table of contents

- Features
- Requirements
- Installation
- Configuration
- Query parameters
- Consumers
- FAQ
- Maintainers

## Features

- `/router/translate-path?path=<path>` endpoint resolving a Drupal path to
  JSON:API resource info, entity data, and cacheability metadata
- Redirect resolution via the optional Redirect module integration
- Multilingual resolution, including language-prefixed aliases and
  redirects, and the langcode of a path that has a language prefix
- `langCode` and `includeFallback` query parameters, naming the language
  to read a path in
- Non-entity route support (e.g. Views-backed pages)

## Requirements

This module requires the following modules:

- [Path Alias](https://www.drupal.org/project/drupal) (Drupal core)

Optional:

- [Redirect](https://www.drupal.org/project/redirect) (>=1.12), enables
  redirect resolution alongside path translation

## Installation

1. Download and install via Composer:

   ```bash
   composer require drupal/decoupled_router
   ```

1. Enable the module:

   ```bash
   drush en decoupled_router
   ```

## Configuration

This module has no admin form. Its one setting is stored in
`decoupled_router.settings`:

- `absolute_resolved_urls` (boolean, default `true`): whether the
  `resolved` URL in translate-path responses is absolute or relative

Change it via `drush config:set decoupled_router.settings
absolute_resolved_urls false`, or with the Config Manager UI if you export
config to the filesystem. A settings form is tracked in
[#3560110](https://www.drupal.org/project/decoupled_router/issues/3560110).

## Query parameters

- **langCode**

  The language to read the path in, when the path has no language prefix.
  Same as the parameter in
  [JSON:API Multilingual](https://www.drupal.org/project/jsonapi_multilingual).

  Example: `?path=/ueber-uns&langCode=de`

  An alias resolves when it exists in that language. For translatable
  content, the `entity` object includes the `langcode` of the translation
  described when that language has a path prefix.

- **includeFallback**

  Set to `1` to fall back to another translation when the entity has none
  in `langCode`. Without it, a missing translation is a `404`.

  Example: `?path=/ueber-uns&langCode=en&includeFallback=1`

An unknown `langCode`, or one that contradicts the path prefix, is a `422`.
`includeFallback` without `langCode`, or with a value other than `1`, is a
`400`.

## Consumers

This module is backend-only, so anything that can make an HTTP request can
use it, from a hand-rolled `fetch()` to a framework that wires it in for
you.

- [Druxt](https://druxtjs.org) resolves a Nuxt route to the Drupal entity
  behind it through this endpoint, so a decoupled site keeps Drupal's
  aliases and redirects rather than duplicating them in the frontend.
- [Contenta CMS](https://contentacms.org) is where this module began, as
  part of that distribution, alongside
  [Contenta JS](https://github.com/contentacms/contentajs).

## FAQ

**Q: Does this module provide a UI?**

**A:** No. It's a backend-only API module, consumed by whatever decoupled
frontend calls its endpoint. See Consumers above.

**Q: What authentication methods does the endpoint support?**

**A:** `basic_auth`, `cookie`, `oauth2`, and `jwt_auth`, gated by the
`access content` permission.

## Maintainers

- e0ipso - [e0ipso](https://www.drupal.org/u/e0ipso)
- Stuart Clark - [deciphered](https://www.drupal.org/u/deciphered)
- Matt Glaman - [mglaman](https://www.drupal.org/u/mglaman)
