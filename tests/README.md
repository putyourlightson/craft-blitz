# Testing

## Static Analysis

To run static analysis on the plugin, install [PHPStan for Craft CMS](https://github.com/craftcms/phpstan) and run the following command from the root of your project.

```shell
php vendor/bin/phpstan analyse -c vendor/putyourlightson/craft-blitz/phpstan.neon  --memory-limit 1G
```

## Easy Coding Standard

To run the Easy Coding Standard on the plugin, install [ECS for Craft CMS](https://github.com/craftcms/ecs) and run the following command from the root of your project.

```shell
php vendor/bin/ecs check -c vendor/putyourlightson/craft-blitz/ecs.php
```

## Craft 6 tests in DDEV

From the development host, run:

```sh
make test
make test filter=TrackedQueryTest
```

The host’s Blitz test target runs PHP 8.5 and PHPUnit inside DDEV. It installs Craft and Blitz in a uniquely named disposable MySQL database, runs `tests/Native`, and drops that database on exit. The site’s development data and Project Config YAML remain in place.

Set `BLITZ_TEST_REDIS_HOST` to the hostname of a disposable Redis server reachable from DDEV on port 6379 to include the Redis Storage integration test.

The Craft 5 Pest files outside `tests/Native` remain available for comparing behavior during the port. Run `make phpstan` from the development host to check the Craft 6 code.
