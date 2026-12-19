# GPM-587: ClinGen Person Details API

Returns a person's profile and active group memberships for GT and other ClinGen
applications using Passport OAuth2 client credentials.

## Endpoint and implementation

```text
GET /api/clingen/v1/people/{uuid}
```

`uuid` is the GPM Person UUID (`people.uuid`), not the numeric person ID.

- `AuthorizeClingenPeopleClient` validates the bearer token, client ownership,
  explicit `clingen-people-read` scope, and client revocation before person lookup.
- `ClingenPersonFind` loads the person and eligible memberships.
- `ClingenPersonResource` returns only the fields shown below.

Sanctum sessions and user-owned tokens cannot authorize this endpoint.
Wildcard-only tokens are rejected. The current implementation does not use a
client UUID allowlist; a valid client-credentials token with the explicit scope
can access eligible people.

## Membership eligibility

A person must have at least one membership that:

- Has a known start date on or before today in GPM's application timezone.
- Has no end date. Any end date, including a future date, means retired under
  GPM's existing lifecycle rules.
- Is not soft-deleted and belongs to an existing, non-deleted group.

Only memberships meeting these conditions appear in the response. Roles do not
restrict eligibility; memberships without roles also qualify. Group type and
status are not additional filters. Missing, deleted, or ineligible people return
404.

## Response data

```json
{
  "data": {
    "uuid": "PERSON_UUID",
    "first_name": "Alex",
    "last_name": "Smith",
    "email": "alex@example.org",
    "institution": "Example University",
    "credentials": ["PhD", "MD"],
    "memberships": [
      {
        "status": "active",
        "start_date": "2025-01-01",
        "end_date": null,
        "group": {
          "uuid": "GROUP_UUID",
          "name": "Example panel",
          "type": "vcep",
          "affiliation_id": "50001"
        },
        "roles": ["chair", "coordinator"]
      }
    ]
  }
}
```

Institution, group type, and affiliation ID are null when unavailable. Email is
returned as stored, including null. Credentials are names in stored sort order;
roles are names sorted alphabetically. Missing credentials or roles produce
empty arrays. Memberships are ordered by membership ID; dates use `YYYY-MM-DD`.

Biography, account identifiers, permissions, membership notes, training/COI data,
and historical memberships are excluded. Successful responses include
`Cache-Control: no-store, private`.

## How to use

Obtain a client ID and secret for the target GPM environment. An operator can
create a client with:

```sh
php artisan passport:client --client --name="GeneTracker - GPM Person Details API"
```

Keep credentials in a secret store and use HTTPS. Substitute and URL-encode the
values in this token request:

```http
POST /oauth/token HTTP/1.1
Host: <GPM_HOST>
Content-Type: application/x-www-form-urlencoded
Accept: application/json

grant_type=client_credentials&client_id=<CLIENT_ID>&client_secret=<CLIENT_SECRET>&scope=clingen-people-read
```

Use the returned `access_token` as a bearer token:

```http
GET /api/clingen/v1/people/<PERSON_UUID> HTTP/1.1
Host: <GPM_HOST>
Authorization: Bearer <ACCESS_TOKEN>
Accept: application/json
```

Tokens expire after three minutes. Use the token response's `expires_in` to
schedule renewal through another client-credentials request; no refresh token is
issued. Do not log client secrets, bearer tokens, or response bodies.

## Response statuses

| Status | Meaning |
| --- | --- |
| 200 | Person Details returned |
| 401 | Missing, invalid, expired, revoked, or user-owned token; missing/revoked client |
| 403 | Explicit `clingen-people-read` scope missing, including wildcard-only tokens |
| 404 | Unknown/deleted person, numeric ID instead of UUID, or no eligible membership |

Responses, including errors, use JSON.
