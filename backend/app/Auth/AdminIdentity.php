<?php

namespace App\Auth;

/** The signed-in administrator for the current request. */
final class AdminIdentity
{
    /**
     * @param  list<string>  $roles
     * @param  list<string>  $permissions
     */
    public function __construct(
        public readonly string $id,
        public readonly string $sessionId,
        public readonly string $email,
        public readonly string $fullName,
        public readonly array $roles,
        public readonly array $permissions,
    ) {}

    public function can(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'fullName' => $this->fullName,
            'roles' => $this->roles,
            'permissions' => $this->permissions,
        ];
    }
}
