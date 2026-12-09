# GPM-516 — Retire Non-Core Members when Group Becomes Inactive/Retired

## Summary

When a **Group** moves to **Inactive** or **Retired**, every active **GroupMember** is retired automatically, except members holding one of these roles:

- **Coordinator**
- **Grant Liaison**

Chairs are retired along with everyone else. A coordinator can unretire any other member afterwards if needed. Moving a group back to Active does **not** unretire anyone.

## Configuration

`app/Modules/Group/groups.php`:

```php
// Members with ANY of these roles remain active when a group is inactivated/retired. Refers to `roles`.`name`, not id.
'keep_roles_on_inactivation' => [
    'coordinator',
    'grant-liaison',
],
```

Names must exactly match group-scoped `roles.name` values. If the list is empty, or any name does not match a group-scoped role, the status change is refused: the error is logged and returned to the user as a validation error on `group_status_id`, and nothing is changed. This prevents a misconfiguration from retiring coordinators and liaisons.

## Flow

```
PUT /api/groups/{uuid}/status  →  GroupStatusUpdate::handle($group, $newStatus)
  └─ DB transaction
      ├─ update group_status_id
      ├─ if new status is retired/inactive:
      │    RetireNonCoreMembers::handle($group, $newStatus)
      │      └─ MemberRetire::handle($member, now(), "group status changed to <Status>")
      │           for each active member without a keep-role
      │           (dispatches MemberRetired → activity log + DX message stream)
      └─ event(GroupStatusUpdated)
```

Each retired member gets a note appended in `MemberRetire`'s usual format, e.g. `[2026-12-09 10:00:00] Retired: group status changed to Inactive`.

Because retirement goes through `MemberRetire`, each retired membership appears in the activity log and in the message stream exactly as a manual retirement would.

## Front end

`GroupDetail.vue` force-refetches the members list after the Edit Group Info form saves a status of Retired or Inactive, so the Members tab reflects the retirements without a page reload.

## Backfill

For groups that were already Inactive/Retired before this change:

```
php artisan gpm:retire-non-core            # all retired/inactive groups
php artisan gpm:retire-non-core {groupId}  # one group
```

The command uses the same action (and therefore emits the same events), and exits with an error if the keep-role configuration is invalid.

## Test notes

- Change status to **Inactive**/**Retired** → only coordinators and grant liaisons remain active; the Members tab updates without reload; each retired member has a `MemberRetired` entry in the activity log.
- Change status to **Active** → no members are retired or refetched.
- Set `keep_roles_on_inactivation` to `[]` or a bad role name → status change fails with a message on the status field and a log entry; group status is unchanged.
