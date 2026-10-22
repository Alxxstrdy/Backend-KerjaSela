<?php

namespace App\Policies;

use App\Models\JobPost;
use App\Models\User;

class JobPolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->is_active;
    }

    public function update(User $user, JobPost $jobPost): bool
    {
        return $user->id === $jobPost->employer_id;
    }

    public function delete(User $user, JobPost $jobPost): bool
    {
        return $user->id === $jobPost->employer_id;
    }

    public function publish(User $user, JobPost $jobPost): bool
    {
        return $user->id === $jobPost->employer_id;
    }

    public function viewApplications(User $user, JobPost $jobPost): bool
    {
        return $user->id === $jobPost->employer_id;
    }
}
