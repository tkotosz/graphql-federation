# tkotosz/graphql-federation

Schema-first GraphQL Federation v2 subgraphs on webonyx/graphql-php (`src/`, namespace
`Tkotosz\GraphQLFederation\`): the SDL as written, an explicit `Type.field` resolver map,
`_service` and `_entities`. At run time it needs `webonyx/graphql-php` and `psr/log`. It follows
the package skeleton (`php-packages-project/php-package-skeleton`).

- Install: `composer install` (`composer.lock` is not committed: CI resolves the dependencies
  fresh, highest and lowest).
- Tests: `vendor/bin/phpunit`: the subgraph, and the README's usage example
  (`tests/ReadmeTest.php`: it runs the example and compares its output with the `text` block
  after it).
- Static analysis: `vendor/bin/phpstan analyse` (level max, `src/` and `tests/`; with the
  deprecation rules, the PHPUnit extension, the strict rules with `?:` allowed, and
  thecodingmachine/safe's rule: the tests call PHP's functions as their `Safe\` versions).
- Code style: `vendor/bin/phpcs` (PSR-12, and classes imported with `use`, root-namespace ones too),
  `vendor/bin/phpcbf` fixes what it reports; long lines are wrapped by hand.
- CI (`.github/workflows/ci.yml`): its job names are the required checks of the "CI must pass"
  ruleset; renaming a job or changing the matrix means updating the ruleset. Dependabot watches
  the GitHub Actions and, weekly, new major versions of the dependencies (a webonyx/graphql-php 16
  opens a pull request widening the constraint).
