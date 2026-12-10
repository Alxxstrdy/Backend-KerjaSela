<?php

namespace App\Policies;

use App\Models\JobPost;
use App\Models\JobQuestion;
use App\Models\User;

class JobQuestionPolicy
{
    /**
     * Pertanyaan boleh diajukan siapa pun yang aktif, kecuali pemberi task.
     */
    public function create(User $user, JobPost $job): bool
    {
        return $user->is_active && $user->id !== $job->employer_id;
    }

    /**
     * Hanya pemberi task yang boleh menjawab pertanyaan pada task-nya.
     */
    public function answer(User $user, JobQuestion $question): bool
    {
        return $user->id === $question->job?->employer_id;
    }
}
