<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class OrApiTokenValidator
{
    private const CONNECTION = 'or_primary';

    public function isValid(string $token): bool
    {
        if ($token === '') {
            return false;
        }

        $apiKey = DB::connection(self::CONNECTION)
            ->table('api_keys')
            ->select(['id', 'user_id'])
            ->where('key', $token)
            ->first();

        if (! $apiKey) {
            return false;
        }

        return DB::connection(self::CONNECTION)
            ->table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', User::class)
            ->where('model_has_roles.model_id', $apiKey->user_id)
            ->where('roles.name', 'api')
            ->exists();
    }
}
