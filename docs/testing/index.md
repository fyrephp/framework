# Testing

Use PHPUnit to exercise your application through HTTP requests, console commands, and database fixtures. The testing traits also let you inspect outgoing requests, email, queued jobs, and logs.

## Table of Contents

- [Testing workflow](#testing-workflow)
- [Installation](#installation)
- [PHPStan extensions](#phpstan-extensions)
- [Testing overview](#testing-overview)
- [Pages in this section](#pages-in-this-section)

## Testing workflow

In the [application skeleton](../getting-started.md#create-an-application), add tests under `tests/TestCase/` and run `composer test` from the project root. The supplied tests run without external services.

Review [Test configuration](configuration.md) before adding tests that use a database or other services, then extend [`TestCase`](test-case.md). Use [Fixtures](fixtures.md) for database state and add the traits you need for each test.

Use [Entity Factories](../orm/factories.md) to build individual records with different field values or states. Use [Timers](timers.md) to measure a single operation or [Benchmark](benchmark.md) to compare repeated calls.

## Installation

The skeleton includes PHPUnit, PHPStan, and PHP CS Fixer as development dependencies. Run `composer install` in a fresh checkout. Use `composer stan` for static analysis and `composer cs` to check formatting.

If you installed `fyre/framework` separately, add PHPUnit to run application tests.

```bash
composer require --dev phpunit/phpunit:^13
```

For the optional PHPStan and PHP CS Fixer integrations, install the tools you plan to use.

```bash
composer require --dev phpstan/phpstan:^2.3
composer require --dev friendsofphp/php-cs-fixer:^3.95
```

## PHPStan extensions

Register the model return type extensions in your PHPStan configuration to infer concrete model classes from `model('Users')` and `ModelRegistry::use('Users')`:

```neon
services:
    -
        class: Fyre\TestSuite\PhpStan\Extensions\ModelFunctionReturnTypeExtension
        tags:
            - phpstan.broker.dynamicFunctionReturnTypeExtension
    -
        class: Fyre\TestSuite\PhpStan\Extensions\ModelRegistryUseReturnTypeExtension
        tags:
            - phpstan.broker.dynamicMethodReturnTypeExtension
```

Both extensions default to the `App\Models` namespace. Configure their `modelNamespaces` argument for other namespaces, or `modelNamespacesOverrides` for per-class overrides. Unknown aliases and non-constant strings fall back to `Fyre\ORM\Model`.

Register the database type extensions to infer concrete classes from `type('decimal')` and `TypeParser::use('decimal')`, including the `numeric-string|null` return type of `DecimalType::parse()`:

```neon
services:
    -
        class: Fyre\TestSuite\PhpStan\Extensions\TypeFunctionReturnTypeExtension
        tags:
            - phpstan.broker.dynamicFunctionReturnTypeExtension
    -
        class: Fyre\TestSuite\PhpStan\Extensions\TypeParserUseReturnTypeExtension
        tags:
            - phpstan.broker.dynamicMethodReturnTypeExtension
```

Both extensions use the default `TypeParser` mappings and aliases. Unknown literal names resolve to `StringType`, matching the runtime fallback; non-constant names retain `Type`. Calling `type()` or `type(null)` returns `TypeParser`.

If your application calls `TypeParser::map()`, configure the same mappings on both extensions using their `typeMap` argument:

```neon
arguments:
    typeMap:
        money: App\DB\Types\MoneyType
        decimal: App\DB\Types\CustomDecimalType
```

These mappings extend or replace the defaults. Runtime calls to `map()` are not tracked automatically.

## Testing overview

Choose the tool by what the test needs:

| Tool | Purpose |
| --- | --- |
| `TestCase` | framework-aware PHPUnit base class and automatic fixture lifecycle |
| Assertion traits | assertions over captured HTTP responses, console output, mail, and logs |
| Constraints | lower-level PHPUnit constraints for use with `assertThat()` |
| Fixtures | repeatable database rows loaded before a test and removed afterward |
| Integration helpers | in-process application requests and outbound HTTP client mocks |
| `Timer` | elapsed time for named phases that run once |
| `Benchmark` | repeated execution of named callbacks with time and memory results |

Timers and benchmarks report measurements; they are not assertions and do not decide whether a test passes. Compare their results explicitly when a test needs a performance threshold.

## Pages in this section

- [Test configuration](configuration.md) - isolate database connections, queues, cache, and error handling
- [`TestCase`](test-case.md) - base PHPUnit test case for framework-powered tests
- [Constraints](constraints.md) - lower-level PHPUnit constraints behind the higher-level helpers
- [Fixtures](fixtures.md) - define and load repeatable database data
- [Integration Testing](integration.md) - send in-process HTTP requests and assert on responses
- [HTTP Client Testing](http-client.md) - mock outbound `Client` calls
- [Console Testing](console.md) - run commands and assert on captured output
- [Email Testing](mail.md) - capture sent email and assert on recipients, subject, body, and attachments
- [Log Testing](logging.md) - capture log output with in-memory handlers
- [Timers](timers.md) - measure named phases with lightweight timers
- [Benchmark](benchmark.md) - compare named callbacks in-process
