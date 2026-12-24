<?php

declare(strict_types=1);

namespace App\Modules\Discounts\Services;

use App\Core\Exceptions\ValidationException;
use App\Modules\Auth\Actor;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserActions;
use App\Support\Input;
use App\Support\Validation;
use Psr\Log\LoggerInterface;

/**
 * A customer's own discount («تخفیف اختصاصی», `users.discount_percent`): a lasting percent off what they buy for
 * themselves, one of the automatic discounts; 0 removes it. Set from the customer's page, or from their card in the
 * report group — never there for the admin's own account, an agent's, another admin's or a seat of the management; nor is
 * anyone with one made an admin there (UserActions::setRole()), so taking the role off first does not go round it.
 */
final class PersonalDiscounts
{
    public function __construct(
        private readonly UserActions $accounts,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Sets the percent and logs who set it.
     *
     * @param array<string, mixed> $input {percent}
     * @throws ActorRefusedException 403 the admin's own account (from anywhere); from the report group, an agent's, an
     *                               admin's or a seat of the management's too
     * @throws ValidationException 422 on `percent`
     */
    public function set(User $user, Actor $actor, array $input): User
    {
        $percent = Input::wholeOf($input['percent'] ?? null);
        if ($percent === null || $percent > Validation::PERCENT_MAX) {
            throw ValidationException::on('percent', rtrim(Validation::percentRange('درصد تخفیف', least: 0), '.') . '؛ 0 یعنی بدون تخفیف.');
        }
        if ($actor->isGroupAdmin()) {
            match (true) {
                $actor->is($user->id) => throw ActorRefusedException::ownAccount(),
                $user->isAgent() => throw ActorRefusedException::agentAccount(),
                $user->isAdmin() => throw ActorRefusedException::adminDiscount(),
                default => null,
            };
            $seat = $this->accounts->seatRefusal($user);
            if ($seat !== null) {
                throw $seat;
            }
        }
        // An admin gives themselves no prices of their own — one working the bot's management with the owner's seat too.
        if ($actor->is($user->id)) {
            throw ActorRefusedException::ownPrices();
        }

        $user->forceFill(['discount_percent' => $percent])->save();
        $this->logger->info('Customer #{customer} given a discount of {percent}% by {reviewer}', ['customer' => $user->id, 'percent' => $percent, 'reviewer' => $actor->reviewer]);

        return $user;
    }
}
