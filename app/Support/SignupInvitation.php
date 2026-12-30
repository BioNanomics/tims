<?php

namespace App\Support;

use App\Models\FounderInvitation;
use App\Models\LocationJoinToken;
use App\Models\LocationPendingJoin;
use Illuminate\Http\Request;

/**
 * What lets someone create an account (#255): a founder invitation, an emailed invitation to a
 * team, or a team's join link. Each has its own parameter on the registration page.
 */
final class SignupInvitation
{
    public const FOUNDER = 'founder_invitation';

    public const MEMBER = 'member_invitation';

    public const JOIN_LINK = 'join_link';

    private const MODELS = [
        self::FOUNDER => FounderInvitation::class,
        self::MEMBER => LocationPendingJoin::class,
        self::JOIN_LINK => LocationJoinToken::class,
    ];

    private function __construct(
        public readonly string $type,
        public readonly FounderInvitation|LocationPendingJoin|LocationJoinToken $model,
    ) {}

    /**
     * The valid invitation the request carries, if any. With $lock (inside a transaction), its
     * row is locked, so the same invitation can't be used twice at once.
     */
    public static function fromRequest(Request $request, bool $lock = false): ?self
    {
        [$type, $token] = self::parameter($request);
        if ($type === null) {
            return null;
        }

        $model = self::MODELS[$type]::where('token', $token)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        // A team's invitation stops working if the team was deleted.
        if (! $model?->isValid() || ($type !== self::FOUNDER && ! $model->location)) {
            return null;
        }

        return new self($type, $model);
    }

    /**
     * The invitation parameter the request carries, valid or not, as [name, token].
     *
     * @return array{0: string|null, 1: string|null}
     */
    public static function parameter(Request $request): array
    {
        foreach (array_keys(self::MODELS) as $type) {
            $token = $request->input($type);
            if (is_string($token) && $token !== '') {
                return [$type, $token];
            }
        }

        return [null, null];
    }

    /** The only email this invitation can register. Null for a join link, which takes any. */
    public function email(): ?string
    {
        return $this->type === self::JOIN_LINK ? null : strtolower($this->model->email);
    }
}
