# Form

Forms parse and validate submitted data on the server. Define the fields and validation rules for each form, then decide what to do with valid input.

## Table of Contents

- [Form workflow](#form-workflow)
- [Pages in this section](#pages-in-this-section)

## Form workflow

Define a [Form](forms.md) when you want to reuse the same steps to parse, validate, and process input. The view [Form helper](../view/forms.md) can display the submitted values and any errors.

For [ORM](../orm/index.md) entities and application services, apply [Validators](validators.md) and [Validation Rules](rules.md) directly.

## Pages in this section

- [Forms](forms.md) - define schemas and forms, parse values, validate, and process
- [Validators](validators.md) - define per-field rules, validate input arrays, and return an error map
- [Validation Rules](rules.md) - use built-in `Rule::*()` factories and understand their skip behavior
