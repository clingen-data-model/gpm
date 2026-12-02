<?php

namespace App\Modules\Group\Actions;

use App\Modules\Group\Models\Group;

class InactivationParent
{
    public static function summary(Group $group): array
    {
        return ['name' => $group->display_name, 'affiliation_id' => (string) $group->affiliation_id,
            'parent_name' => self::name($group), 'parent_group_id' => self::id($group),
            'parent_type' => $group->is_scvcep ? 'sccdwg' : 'cdwg'];
    }

    public static function typeId(Group $group): int
    {
        return (int) config('groups.types.'.($group->is_scvcep ? 'sccdwg' : 'cdwg').'.id');
    }

    public static function id(Group $group): ?int
    {
        return self::name($group) !== null ? $group->parent_id : null;
    }

    public static function name(Group $group): ?string
    {
        // Match GroupForm's parent selection: SC-VCEP uses SC-CDWG;
        // GCEP and VCEP use CDWG. Never infer or change a relationship.
        $parent = $group->parent;
        return $parent && (int) $parent->group_type_id === self::typeId($group)
            ? $parent->display_name : null;
    }
}
