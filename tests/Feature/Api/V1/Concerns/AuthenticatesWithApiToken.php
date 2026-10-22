<?php

namespace Tests\Feature\Api\V1\Concerns;

use App\Models\User;

trait AuthenticatesWithApiToken
{
    /**
     * Autentikasi request berikutnya sebagai pengguna yang diberikan memakai
     * Sanctum personal access token.
     *
     * Guard di-reset terlebih dahulu karena Laravel menyimpan user yang
     * sudah terautentikasi pada instance aplikasi, sehingga request kedua
     * di dalam satu test masih memakai user dari request sebelumnya.
     */
    protected function withApiToken(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }
}
