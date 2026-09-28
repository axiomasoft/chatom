<?php

declare(strict_types=1);

namespace Chatom\Members\Contracts;

use Chatom\Attributes\Api;
use Chatom\Members\Data\AddMember;
use Chatom\Members\Data\ChangeMemberRole;
use Chatom\Members\Data\MemberView;
use Chatom\Members\Data\MuteMember;
use Chatom\Members\Data\RemoveMember;
use Chatom\Members\Data\UnmuteMember;

#[Api(since: '1.0')]
interface Members
{
    public function add(AddMember $command): MemberView;

    public function remove(RemoveMember $command): void;

    public function changeRole(ChangeMemberRole $command): MemberView;

    public function mute(MuteMember $command): MemberView;

    public function unmute(UnmuteMember $command): MemberView;
}
