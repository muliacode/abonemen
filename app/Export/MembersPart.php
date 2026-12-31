<?php

namespace App\Export;

/**
 * The Household's Members, as the Members page lists them to everyone in it: name, nickname and the role of the User
 * signed in as the Member. Never an email address or anything else about the User behind it.
 */
final class MembersPart implements ExportPart
{
    public function name(): string
    {
        return 'members';
    }

    public function columns(): array
    {
        return ['id', 'name', 'nickname', 'role'];
    }

    public function rows(ExportContext $context): iterable
    {
        foreach ($context->household->members()->with('user')->orderBy('id')->lazyById(200) as $member) {
            yield [
                'id' => $member->id,
                'name' => $member->name,
                'nickname' => $member->nickname,
                'role' => $member->user?->householdRole($context->household)?->value,
            ];
        }
    }
}
