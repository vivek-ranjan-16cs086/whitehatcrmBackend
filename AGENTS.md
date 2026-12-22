# API changes

Whenever you add, change, rename, or remove an API endpoint or change its behavior, update Swagger in `public/docs/openapi.json` in the same change. This applies to all APIs, including chat, aliases, and changes made through controllers, resources, validation, permissions, or shared services.

Before marking API work complete, verify the following.

- Match the implemented routes, authentication, permissions, parameters, request bodies, required and nullable fields, response schemas, errors, and examples. Check every affected alias and shared schema.
- Refresh the OpenAPI version query in `public/docs/index.html` so Swagger UI loads the updated spec. Keep related README examples consistent.
- Validate the OpenAPI document, check its references, and run the relevant API and documentation tests. Add or update regression coverage for changed contracts.
- Report the Swagger changes and any verification that could not be completed.
