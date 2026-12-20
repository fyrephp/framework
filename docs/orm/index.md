# ORM

The ORM maps tables to models and individual records to entities. Define relationships between models to query and save related records together.

## Table of Contents

- [ORM workflow](#orm-workflow)
- [Pages in this section](#pages-in-this-section)
- [Related](#related)

## ORM workflow

1. Define a [model](models.md) for each table and set up its [relationships](relationships.md).
2. [Query the model](finding.md) to load records as [entities](entities.md).
3. [Create or patch an entity](saving.md) to parse and validate input. Check for errors on the entity and any related entities.
4. Call `save()` to apply [rule sets](rulesets.md) and write changes. Use `delete()` to [remove a record](deleting.md).

When saving an existing entity, the ORM skips unchanged records before checking for errors.

## Pages in this section

- [Models](models.md) - table metadata, query construction, persistence, and model lookup
- [Entities](entities.md) - record state, dirty tracking, errors, and serialization
- [Entity Factories](factories.md) - build or persist sample entities for tests and seeders
- [Finding Data](finding.md) - use `find()`, `get()`, `contain()`, and result sets
- [Saving Data](saving.md) - create and patch entities, save changes, and run bulk updates
- [Deleting Data](deleting.md) - delete entities, configure cascades, and run bulk deletes
- [ORM Relationships](relationships.md) - define associations and load or save related data
- [Rule Sets](rulesets.md) - run model-level integrity rules during saves
- [ORM Traits](traits.md) - add timestamps, soft deletes, and shared model behavior
- [ORM Events](events.md) - use query and persistence lifecycle hooks

## Related

- [Database](../database/index.md) - connections, queries, and schema tooling used by the ORM
- [Form Validators](../form/validators.md) - validate user input and produce error maps
- [Route Bindings](../routing/route-bindings.md) - substitute route arguments with ORM entities
- [Events](../events/index.md) - use the event system behind ORM lifecycle hooks
