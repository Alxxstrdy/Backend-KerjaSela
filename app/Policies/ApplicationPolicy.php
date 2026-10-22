<?php

namespace App\Policies;

use App\Models\JobApplication;
use App\Models\User;

class ApplicationPolicy
{
    public function view(User $user, JobApplication $application): bool
    {
        return $user->id === $application->worker_id
            || $user->id === $application->job?->employer_id;
    }

    public function accept(User $user, JobApplication $application): bool
    {
        return $user->id === $application->job?->employer_id;
    }

    public function reject(User $user, JobApplication $application): bool
    {
        return $user->id === $application->job?->employer_id;
    }
}
