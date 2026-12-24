<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Modules\Auth\Credentials;
use App\Support\Password;
use PHPUnit\Framework\TestCase;

/**
 * The rules for the panel's login, wherever it is set (the installer, the recovery, the owner's own change): a
 * password long enough, and no longer than what bcrypt reads of it — past that a hash would open the panel with only its
 * start —, counted in bytes, so a Persian letter is two.
 */
final class CredentialsTest extends TestCase
{
    public function testAPasswordBcryptReadsWholeIsTaken(): void
    {
        $password = str_repeat('a', Password::MAX_BYTES);
        [$credentials, $errors] = Credentials::fromInput(['username' => 'owner', 'password' => $password, 'password_confirmation' => $password]);

        self::assertSame([], $errors);
        self::assertSame($password, $credentials->password);
    }

    public function testALongerOneIsRefusedInBytesSoPersianLettersCountTwice(): void
    {
        $persian = str_repeat('ر', intdiv(Password::MAX_BYTES, 2) + 1);

        foreach ([str_repeat('a', Password::MAX_BYTES + 1), $persian] as $password) {
            [, $errors] = Credentials::fromInput(['username' => 'owner', 'password' => $password, 'password_confirmation' => $password]);

            self::assertSame(['password'], array_keys($errors), $password);
            self::assertStringContainsString((string) Password::MAX_BYTES, $errors['password'][0]);
        }
    }

    public function testTooShortStaysTheFirstWordAndAKeptPasswordIsNotMeasured(): void
    {
        [, $errors] = Credentials::fromInput(['username' => 'owner', 'password' => 'short', 'password_confirmation' => 'short']);
        self::assertStringContainsString((string) Password::MIN_LENGTH, $errors['password'][0]);

        [$credentials, $errors] = Credentials::fromInput(['username' => 'owner', 'password' => '', 'password_confirmation' => ''], keepPassword: true);
        self::assertSame([], $errors);
        self::assertNull($credentials->password, 'left blank, the kept one stays');
    }

    public function testTheLeastIsCountedInCharactersSoEightPersianLettersDo(): void
    {
        $refused = static fn(string $password): array => array_keys(Credentials::fromInput(['username' => 'owner', 'password' => $password, 'password_confirmation' => $password])[1]);

        self::assertSame([], $refused(str_repeat('ر', Password::MIN_LENGTH)));
        self::assertSame(['password'], $refused(str_repeat('ر', Password::MIN_LENGTH - 1)), 'fourteen bytes, seven letters');
    }

    public function testAPasswordTypedTwiceDifferentlyIsRefusedUnderItsRepeatAndABlankOneIsKeptOnlyWhenAsked(): void
    {
        $refused = static fn(array $input, bool $keep = false): array => array_keys(Credentials::fromInput($input + ['username' => 'owner'], $keep)[1]);

        self::assertSame(['password_confirmation'], $refused(['password' => 'long-enough', 'password_confirmation' => 'long-enougH']));
        self::assertSame(['password'], $refused(['password' => '', 'password_confirmation' => '']), 'none, where none is kept');
        self::assertSame(['password'], $refused(['password' => '', 'password_confirmation' => 'long-enough'], true), 'half typed is not left blank');
        self::assertSame(['password'], $refused(['password' => "long\0enough", 'password_confirmation' => "long\0enough"]), 'bcrypt would read "long" alone');
    }

    public function testALoginNameIsLatinLettersDigitsAndAFewSignsTwoToSixtyFour(): void
    {
        foreach (['ab', 'Owner_1.x@shop-2', str_repeat('a', 64)] as $taken) {
            self::assertSame([[], $taken], [self::named($taken)[1], self::named($taken)[0]->username]);
        }
        foreach (['', 'a', str_repeat('a', 65), 'مدیر', 'two words', "own\ner"] as $refused) {
            self::assertSame(['username'], array_keys(self::named($refused)[1]), $refused);
        }
    }

    /** @return array{Credentials, array<string, list<string>>} */
    private static function named(string $username): array
    {
        return Credentials::fromInput(['username' => $username, 'password' => 'long-enough', 'password_confirmation' => 'long-enough']);
    }
}
