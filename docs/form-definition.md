# Formstead form definition v1

A definition transfers the settings needed to recreate one form. Start with [formstead.json](examples/formstead.json). In **Create form**, open **Import a form from JSON**. Either paste UTF-8 JSON or select one file of at most 48 KiB. The whole panel request, including multipart boundaries, must fit in 65,536 bytes.

Review the normalized origins, field order and limits. You can edit the preview before saving or cancel without creating a record. The imported form starts with submissions disabled and a blank notification recipient. Enabling it may use the installation's default recipient. After saving, use the new URL under **Integration**. The original form remains unchanged.

Use **Settings → Download formstead.json** to export the saved revision. Save edits first if you want them included. Review field labels and origins for private information before sharing the file. The format has no endpoint, identifiers, revision, active state, recipients, credentials or submissions.

## Contract

Use [JSON Schema 2020-12](schemas/formstead-form-v1.schema.json) for structural validation. All listed properties are required. Extra properties are rejected, including a top-level $schema property. Use integer literals for the version and character limits.

| Property | Meaning |
| --- | --- |
| schemaVersion | Integer 1, independent of the Formstead release and database schema |
| name | Form name, 1–200 characters |
| language | "en", "pl" or null to inherit the installation language |
| allowedOrigins | Array of 1–20 website origins, one per string |
| fields | Ordered array of 1–20 field objects |
| fields[].name | Unique technical name matching `^[a-z][a-z0-9_]{0,63}$` |
| fields[].label | Visible text, 1–120 characters |
| fields[].type | "text", "email" or "textarea" |
| fields[].required | Boolean true or false |
| fields[].maxLength | Integer from 1 through 10000 |

The panel validates locally, including rules beyond the schema. Names and labels must be nonblank after trimming. Use single-line text. Saving or exporting replaces line breaks and NUL characters with spaces and trims surrounding whitespace. Export leaves the stored record unchanged. Use HTTPS, or HTTP only on localhost, 127.0.0.1 or [::1]. Omit credentials, paths, trailing slashes, queries and fragments. Include non-default ports. The panel lowercases hosts, removes default ports and merges duplicate origins. For example, https://EXAMPLE.com:443 becomes https://example.com. After a change of domain, review the origin list before enabling submissions.
