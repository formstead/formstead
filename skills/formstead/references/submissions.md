# Formstead browser submission API

Use the full endpoint from **Integration** on a saved, active form. The endpoint accepts submissions only. It does not provide inbox access. Use the generated HTML and JavaScript as the reference for the installed version.

## Browser request

For this example create required text field `name` (10 characters) and required email field `email` (254). Allow `https://site.example.test` on the form. Replace both example hosts and the code before testing. The browser supplies Origin. The form page's exact scheme, host and non-default port must match. An origin has no path or trailing slash. Use HTTPS, or HTTP on localhost, 127.0.0.1 or [::1] for local preview.

```http
POST /f/7k3m2p9x HTTP/1.1
Host: forms.example.test
Origin: https://site.example.test
Content-Type: application/json
Idempotency-Key: 89e30896-c7ad-4af3-9d52-39961b2f8798

{"fields":{"name":"Alex","email":"alex@example.test"},"website":""}
```

Use fetch with `credentials: 'omit'`. Cross-origin browsers first send OPTIONS with Access-Control-Request-Method POST and Access-Control-Request-Headers content-type, idempotency-key. Expect 204, an exact Access-Control-Allow-Origin, method POST and those two allowed headers. Do not add authorization or custom headers. A blocked preflight or missing CORS headers may appear as a network error with no readable status.

- Send a JSON object of at most 65,536 bytes in UTF-8. The required `fields` object maps technical names to strings. No arrays, nested objects, files or extra keys. Types are text, email and textarea. Respect the configured character limits and required flags. A required field cannot be blank. Nonblank email must validate.
- Keep the optional string `website` outside fields. Bind it to a separate hidden, unnamed honeypot input, empty for humans. Nonempty values deliberately receive 201 without creating a record.
- Generate a fresh crypto.randomUUID() per new attempt. The key accepts 1–128 ASCII letters, digits, underscores or hyphens. Keep one pending key and serialized body per form, disable the button during the request and preserve the pair after an uncertain result.
- Within 24 hours a replay to the same active form with the same key and field values returns the previous receipt. Field order does not matter. After an edit or a confirmed success, use a fresh key. After expiry verify the inbox before trying again.

## Responses

The form language can change human messages. Branch on status and machine codes. Render messages as plain text. The following are English examples.

| HTTP status | Action |
| --- | --- |
| 201 | Require ok=true and a string receipt of exactly 32 lowercase hexadecimal digits. Clear the form and pending key on success. Verify the first entry in Submissions. |
| 400 | Check JSON, key format, value types and preflight headers. |
| 403 | Check HTTPS and the exact allowed origin. |
| 404 | Check the endpoint, rewrite rules and active state. |
| 405 | Submit with POST. OPTIONS is for preflight. |
| 409 | The same key was used with different values. Check the attempt before starting another. |
| 413 | Reduce the encoded request size. |
| 415 | Send application/json. |
| 422 | Display errors by field, focus the first invalid control and show a form message even when errors is empty. Check unknown names. |
| 429 | Wait for Retry-After in seconds when readable. Limit is 10 attempts per IP per form and 100 per form per minute. |
| 503 | Maintenance or temporary failure. Wait, retain the attempt and report any reference to the owner. |

On timeout (the embed uses 15 seconds), invalid JSON, missing receipt or network failure, keep values and show an uncertain state. Let the user retry unchanged with the same key. Never submit in an automatic loop. A successful HTTP response alone does not establish inbox delivery.

## Example messages

201 after the example request, with an illustrative receipt:

```json
{"ok":true,"receipt":"014b01809c4387b649177e125cbea25c"}
```

409 after changing the name while reusing that key:

```json
{"ok":false,"code":"idempotency_conflict","message":"This key was used for a different submission."}
```

422 for an invalid email on a new attempt:

```json
{"ok":false,"code":"validation_failed","message":"Check the highlighted fields.","errors":{"email":"Enter a valid email address."}}
```

429 when the attempt budget is exhausted:

```json
{"ok":false,"code":"rate_limited","message":"Too many attempts. Try again shortly."}
```
