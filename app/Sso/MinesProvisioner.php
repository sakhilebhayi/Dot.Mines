<?php

namespace App\Sso;

use App\Actions\Ecosystem\LinkUserFromInfoDot;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use App\Support\ApiPayload;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * What the shared sign-in package needs to know about Mines' users table. Matching order and the claim flow live in the
 * package; this class reads and writes users and enforces Mines' rules at the two points that matter:
 *
 *  - create(): only for an invited person (InvitedAccount). Never team, role or permission.
 *  - hasVerifiedEmail(): an account that carries authority (an admin or owner role anywhere, an owner of a company team,
 *    or any account with two-step sign-in set up) is never linked silently by email, even when both sides say verified.
 *    It proves the mailbox with the emailed code once; after that its stored InfoDot id is the identity.
 *
 * It never touches a password, two-factor settings, tokens, sessions, roles or team memberships.
 *
 * R-81: only while Dot Connect is switched on (DOTCONNECT_ENABLED), a finished sign-in opens the Mines team linked to the
 * InfoDot company the person is working in, and only when they already belong to that team: the same rule, and the
 * same code, as the older sign-in (LinkUserFromInfoDot::selectTeam). Nobody is added to or removed from a team and no
 * role or permission is read or changed. With the switch off afterSignIn() does nothing, as it always did.
 */
class MinesProvisioner implements UserProvisioner
{
    #[\Override]
    public function findByUuid(string $uuid): ?Authenticatable
    {
        return User::query()->where('infodot_user_uuid', $uuid)->first();
    }

    #[\Override]
    public function findByEmail(string $email): ?Authenticatable
    {
        $user = User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();

        return $user instanceof User ? $user : null;
    }

    #[\Override]
    public function uuidOf(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->infodot_user_uuid : null;
    }

    #[\Override]
    public function hasVerifiedEmail(Authenticatable $user): bool
    {
        return $user instanceof User && $user->email_verified_at !== null && ! self::carriesAuthority($user);
    }

    public static function carriesAuthority(User $user): bool
    {
        return filled($user->two_factor_secret)
            || $user->roles()->whereIn('name', ['admin', 'owner'])->exists()
            || $user->ownedTeams()->where('personal_team', false)->exists();
    }

    #[\Override]
    public function link(Authenticatable $user, string $uuid): void
    {
        if ($user instanceof User) {
            $user->forceFill(['infodot_user_uuid' => $uuid])->save();
        }
    }

    #[\Override]
    public function confirmEmail(Authenticatable $user): void
    {
        if ($user instanceof User && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }

    #[\Override]
    public function create(array $claims): ?Authenticatable
    {
        if (! InvitedAccount::allowed($claims['email'])) {
            Log::notice('Central sign-in refused: no Mines account and no pending invitation for this address.');

            return null;
        }

        return InvitedAccount::create($claims['email'], $claims['name'], $claims['sub']);
    }

    #[\Override]
    public function afterSignIn(Authenticatable $user, array $claims): void
    {
        // With Dot Connect off: nothing. The team is never chosen here: EnsureTeamContext and the person's own memberships decide.
        if (! $user instanceof User || blank($user->infodot_user_uuid) || ! Connect::enabled()) {
            return;
        }

        try {
            $context = ApiPayload::assoc(app(PersonContext::class)->for($user->infodot_user_uuid));
        } catch (ConnectUnavailable $e) {
            // InfoDot could not be asked: the sign-in completes exactly as it does with the switch off.
            Log::warning('Dot Connect: the business context could not be read at sign-in.', ['reason' => $e->reason]);

            return;
        } catch (\Throwable $e) {
            report($e);

            return;
        }

        // A person InfoDot does not know, or calls suspended or unverified, is left exactly as they are (InfoDot's own
        // sign-in is what refuses them). Only the active company is read: no list of companies, no role.
        if (ApiPayload::str(ApiPayload::assoc($context['person'] ?? null)['status'] ?? null) !== 'active') {
            return;
        }

        app(LinkUserFromInfoDot::class)->selectTeam($user, ['current_team_uuid' => $context['active_company_uuid'] ?? null]);
    }

    #[\Override]
    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        if ($user instanceof User) {
            Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
        }
    }
}
