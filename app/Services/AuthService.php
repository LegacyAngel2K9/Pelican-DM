<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RoleModel;
use App\Models\UserModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Session\SessionInterface;
use DomainException;
use RuntimeException;
use Throwable;

final class AuthService
{
    /** @var array{memory_cost: int, time_cost: int, threads: int} */
    private const ARGON_OPTIONS = [
        'memory_cost' => 65_536,
        'time_cost'   => 4,
        'threads'     => 2,
    ];

    private static ?string $dummyPasswordHash = null;

    public function __construct(
        private readonly UserModel $users,
        private readonly RoleModel $roles,
        private readonly BaseConnection $database,
        private readonly SessionInterface $session,
        private readonly AuthorizationService $authorization,
        private readonly LoginThrottleService $throttle,
        private readonly AuditService $audit,
    ) {
    }

    public function register(
        string $email,
        string $displayName,
        string $password,
        string $role = 'customer',
        ?int $assignedBy = null,
        ?string $ipAddress = null,
    ): int {
        $email       = UserModel::normalizeEmail($email);
        $displayName = trim($displayName);
        $role        = strtolower(trim($role));

        $this->validateRegistration($email, $displayName, $password, $role);

        if ($this->users->findByEmail($email) !== null) {
            throw new DomainException('An account with this email address already exists.');
        }

        $roleRecord = $this->roles->findByName($role);

        if ($roleRecord === null) {
            throw new RuntimeException('Required roles are missing. Run the RolesSeeder.');
        }

        $passwordHash = password_hash($password, PASSWORD_ARGON2ID, self::ARGON_OPTIONS);

        if (! is_string($passwordHash)) {
            throw new RuntimeException('Password hashing failed.');
        }

        $this->database->transBegin();

        try {
            $inserted = $this->users->insert([
                'email'         => $email,
                'display_name'  => $displayName,
                'password_hash' => $passwordHash,
                'status'        => 'active',
            ], true);

            if ($inserted === false) {
                throw new DomainException('The account could not be created.');
            }

            $userId = (int) $inserted;

            $assigned = $this->database->table('user_roles')->insert([
                'user_id'     => $userId,
                'role_id'     => (int) $roleRecord['id'],
                'assigned_by' => $assignedBy,
                'created_at'  => gmdate('Y-m-d H:i:s'),
            ]);

            if (! $assigned) {
                throw new RuntimeException('The account role could not be assigned.');
            }

            $this->audit->record(
                $assignedBy ?? $userId,
                'user.created',
                'user',
                $userId,
                $ipAddress,
                ['role' => $role],
            );

            if (! $this->database->transCommit()) {
                throw new RuntimeException('The account transaction could not be committed.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof DomainException || $exception instanceof RuntimeException) {
                throw $exception;
            }

            throw new DomainException('The account could not be created.', previous: $exception);
        }

        return $userId;
    }

    public function attempt(string $email, string $password, string $ipAddress): AuthenticationResult
    {
        $email = UserModel::normalizeEmail($email);

        if ($this->throttle->isBlocked($email, $ipAddress)) {
            $this->audit->securityEvent('auth.login_throttled', 'warning', null, $ipAddress);

            return new AuthenticationResult(
                false,
                'Too many sign-in attempts. Wait 15 minutes and try again.',
                throttled: true,
            );
        }

        $user = $this->users->findByEmail($email);
        $hash = is_array($user) ? (string) $user['password_hash'] : $this->dummyPasswordHash();
        $validPassword = password_verify($password, $hash);
        $active = is_array($user) && ($user['status'] ?? null) === 'active';

        if (! $validPassword || ! $active || ! is_array($user)) {
            $this->throttle->record($email, $ipAddress, false);
            $this->audit->securityEvent(
                'auth.login_failed',
                'notice',
                is_array($user) ? (int) $user['id'] : null,
                $ipAddress,
            );

            return new AuthenticationResult(false, 'Invalid email address or password.');
        }

        $userId = (int) $user['id'];

        if (password_needs_rehash($hash, PASSWORD_ARGON2ID, self::ARGON_OPTIONS)) {
            $newHash = password_hash($password, PASSWORD_ARGON2ID, self::ARGON_OPTIONS);

            if (is_string($newHash)) {
                $this->users->update($userId, ['password_hash' => $newHash]);
            }
        }

        $this->users->update($userId, ['last_login_at' => gmdate('Y-m-d H:i:s')]);
        $this->throttle->record($email, $ipAddress, true);
        $this->audit->record($userId, 'auth.login', 'user', $userId, $ipAddress);

        $this->session->regenerate(true);
        $this->session->set([
            'user_id'          => $userId,
            'authenticated_at' => time(),
        ]);

        return new AuthenticationResult(true, 'Signed in successfully.', $userId);
    }

    public function logout(?string $ipAddress = null): void
    {
        $userId = $this->userId();

        if ($userId !== null) {
            $this->audit->record($userId, 'auth.logout', 'user', $userId, $ipAddress);
        }

        $this->session->destroy();
    }

    public function isAuthenticated(): bool
    {
        return $this->currentUser() !== null;
    }

    public function userId(): ?int
    {
        $userId = $this->session->get('user_id');

        return is_numeric($userId) && (int) $userId > 0 ? (int) $userId : null;
    }

    /**
     * @return array{id: int, email: string, display_name: string, status: string, last_login_at: ?string, roles: list<string>}|null
     */
    public function currentUser(): ?array
    {
        $userId = $this->userId();

        if ($userId === null) {
            return null;
        }

        $user = $this->users->find($userId);

        if (! is_array($user) || ($user['status'] ?? null) !== 'active') {
            $this->session->destroy();

            return null;
        }

        return [
            'id'            => (int) $user['id'],
            'email'         => (string) $user['email'],
            'display_name'  => (string) $user['display_name'],
            'status'        => (string) $user['status'],
            'last_login_at' => isset($user['last_login_at']) ? (string) $user['last_login_at'] : null,
            'roles'         => $this->authorization->rolesForUser($userId),
        ];
    }

    private function validateRegistration(string $email, string $displayName, string $password, string $role): void
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254) {
            throw new DomainException('The email address is invalid.');
        }

        $nameLength = mb_strlen($displayName, 'UTF-8');

        if ($nameLength < 2 || $nameLength > 120) {
            throw new DomainException('The name must contain between 2 and 120 characters.');
        }

        $passwordLength = strlen($password);

        if ($passwordLength < 12 || $passwordLength > 4096) {
            throw new DomainException('The password must contain at least 12 characters.');
        }

        if (! in_array($role, ['administrator', 'customer'], true)) {
            throw new DomainException('Invalid role.');
        }
    }

    private function dummyPasswordHash(): string
    {
        if (self::$dummyPasswordHash === null) {
            $hash = password_hash(random_bytes(32), PASSWORD_ARGON2ID, self::ARGON_OPTIONS);

            if (! is_string($hash)) {
                throw new RuntimeException('Password hashing failed.');
            }

            self::$dummyPasswordHash = $hash;
        }

        return self::$dummyPasswordHash;
    }
}
