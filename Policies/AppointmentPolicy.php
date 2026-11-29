<?php

declare(strict_types=1);

namespace Modules\Appointments\Policies;

use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;
use Modules\Appointments\Models\Appointment;

class AppointmentPolicy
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
        return $authUser->can('ViewAny:Appointment');
    }

    public function view(AuthUser $authUser, Appointment $appointment): bool
    {
        return $authUser->can('View:Appointment') || $this->isHost($authUser, $appointment);
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:Appointment');
    }

    public function update(AuthUser $authUser, Appointment $appointment): bool
    {
        return $authUser->can('Update:Appointment') || $this->isHost($authUser, $appointment);
    }

    public function delete(AuthUser $authUser, Appointment $appointment): bool
    {
        return $authUser->can('Delete:Appointment');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:Appointment');
    }

    public function restore(AuthUser $authUser, Appointment $appointment): bool
    {
        return $authUser->can('Restore:Appointment');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:Appointment');
    }

    public function forceDelete(AuthUser $authUser, Appointment $appointment): bool
    {
        return $authUser->can('ForceDelete:Appointment');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:Appointment');
    }

    public function replicate(AuthUser $authUser, Appointment $appointment): bool
    {
        return $authUser->can('Replicate:Appointment');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:Appointment');
    }

    protected function isHost(AuthUser $authUser, Appointment $appointment): bool
    {
        return $appointment->host_user_id !== null
            && (int) $appointment->host_user_id === (int) $authUser->getAuthIdentifier();
    }
}
