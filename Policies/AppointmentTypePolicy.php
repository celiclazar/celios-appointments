<?php

declare(strict_types=1);

namespace Modules\Appointments\Policies;

use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;
use Modules\Appointments\Models\AppointmentType;

class AppointmentTypePolicy
{
    use HandlesAuthorization;

    public function before(AuthUser $authUser, string $ability): ?bool
    {
        if (method_exists($authUser, 'hasRole') && ($authUser->hasRole('super_admin') || $authUser->hasRole('super-admin'))) {
            return true;
        }

        return null;
    }

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:AppointmentType');
    }

    public function view(AuthUser $authUser, AppointmentType $type): bool
    {
        return $authUser->can('View:AppointmentType');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:AppointmentType');
    }

    public function update(AuthUser $authUser, AppointmentType $type): bool
    {
        return $authUser->can('Update:AppointmentType');
    }

    public function delete(AuthUser $authUser, AppointmentType $type): bool
    {
        return $authUser->can('Delete:AppointmentType');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:AppointmentType');
    }

    public function restore(AuthUser $authUser, AppointmentType $type): bool
    {
        return $authUser->can('Restore:AppointmentType');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:AppointmentType');
    }

    public function forceDelete(AuthUser $authUser, AppointmentType $type): bool
    {
        return $authUser->can('ForceDelete:AppointmentType');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:AppointmentType');
    }

    public function replicate(AuthUser $authUser, AppointmentType $type): bool
    {
        return $authUser->can('Replicate:AppointmentType');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:AppointmentType');
    }
}
