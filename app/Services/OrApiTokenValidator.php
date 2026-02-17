<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class OrApiTokenValidator
{
    private const CONNECTION = 'or_primary';

    /**
     * @var array<string, ?object>
     */
    private array $userCache = [];

    public function isValid(string $token): bool
    {
        return $this->resolveUser($token) !== null;
    }

    public function resolveUser(string $token): ?object
    {
        if ($token === '') {
            return null;
        }

        if (array_key_exists($token, $this->userCache)) {
            return $this->userCache[$token];
        }

        $user = DB::connection(self::CONNECTION)
            ->table('api_keys')
            ->join('users', 'users.id', '=', 'api_keys.user_id')
            ->join('model_has_roles', function ($join): void {
                $join->on('model_has_roles.model_id', '=', 'api_keys.user_id')
                    ->where('model_has_roles.model_type', User::class);
            })
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', 'api')
            ->where('api_keys.key', $token)
            ->select([
                'users.id as user_id',
                'users.email',
                'users.name',
            ])
            ->first();

        $this->userCache[$token] = $user ?: null;

        return $this->userCache[$token];
    }
}
