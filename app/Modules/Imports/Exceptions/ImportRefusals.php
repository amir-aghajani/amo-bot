<?php

declare(strict_types=1);

namespace App\Modules\Imports\Exceptions;

use App\Core\Exceptions\ValidationException;

/**
 * The refusals of an import, in the owner's words, each a 422 under the field it is about: the backup file (`file`),
 * a database connection (its fields), the import itself (`import`: another one under way, one not at that phase), the
 * owner's choices (`choices.…`).
 */
final class ImportRefusals
{
    public const NO_FILE = 'فایل پشتیبان ربات قبلی را انتخاب کنید.';
    public const TOO_LARGE = 'فایل بزرگ‌تر از چیزی است که هاست می‌پذیرد (%s)؛ حد بارگذاری را در تنظیمات PHP هاست بالا ببرید یا فایل را فشرده (zip) بارگذاری کنید.';
    // «.sql» is set apart (U+2068…U+2069): in a right-to-left line it would read «sql.».
    public const NOT_A_DUMP = "این فایل، پشتیبان دیتابیس نیست؛ فایل \u{2068}.sql\u{2069} پشتیبان ربات قبلی را بارگذاری کنید، یا zip یا gz آن را.";
    public const NO_SQL_IN_ZIP = "در این فایل zip هیچ فایل \u{2068}.sql\u{2069} پیدا نشد.";
    public const ENCRYPTED_ZIP = "این فایل zip رمز دارد؛ آن را با رمزش باز کنید و فایل \u{2068}.sql\u{2069} داخلش را بارگذاری کنید، یا از phpMyAdmin خروجی بگیرید.";
    public const BROKEN = 'این فایل ناقص است یا خراب شده و تا آخر خوانده نشد؛ پشتیبان را دوباره بگیرید و بارگذاری کنید.';
    /**
     * A row — of a backup or of the other bot's database — past this host database's max_allowed_packet: a new backup
     * is the same file, the host's limit is what helps.
     */
    public const ROW_TOO_LARGE = 'یک ردیف داده‌های ربات قبلی از سقفی که دیتابیس این هاست در یک دستور می‌پذیرد (max_allowed_packet) بزرگ‌تر است؛ از پشتیبانی هاست بخواهید این سقف را بالا ببرد و دوباره امتحان کنید.';
    /** %s: Schema::TABLES_MOST — a file of a whole host's databases, or no bot's. */
    public const TOO_MANY_TABLES = 'این فایل بیش از %s جدول دارد؛ فقط پشتیبان دیتابیس ربات قبلی را بارگذاری کنید، نه همه دیتابیس‌های هاست.';
    public const NO_ZIP = "افزونه zip روی این هاست فعال نیست؛ فایل \u{2068}.sql\u{2069} را از داخل zip دربیاورید و همان را بارگذاری کنید.";
    public const NO_SPACE = 'فضای خالی هاست برای نگه داشتن و باز کردن این فایل کافی نیست؛ کمی جا باز کنید و دوباره امتحان کنید.';
    /** %s: the most a backup may unpack to (Messages::bytes()). */
    public const UNPACKS_TOO_LARGE = 'این فایل فشرده باز که شود از %s بزرگ‌تر است؛ چنین پشتیبانی خوانده نمی‌شود.';
    public const GONE = 'آنچه این انتقال از آن خوانده می‌شد دیگر در دسترس نیست؛ انتقال را لغو کنید و از نو شروع کنید.';
    public const HOST_MISSING = 'آدرس سرور دیتابیس ربات قبلی را وارد کنید.';
    public const HOST_INVALID = 'آدرس سرور دیتابیس درست نیست؛ فقط نام یا IP سرور را بنویسید (مثلا localhost).';
    /** A link-local address (Core\Http\LinkLocal). */
    public const HOST_LINK_LOCAL = "آدرس سرور دیتابیس از آدرس‌های داخلی خود هاست است (\u{2068}169.254.x.x\u{2069} یا \u{2068}fe80::\u{2069}) و فروشگاه به آن وصل نمی‌شود؛ آدرس خود سرور دیتابیس را بنویسید.";
    public const PORT_INVALID = 'پورت باید عددی بین 1 تا 65535 باشد.';
    public const DATABASE_MISSING = 'نام دیتابیس ربات قبلی را وارد کنید.';
    public const USERNAME_MISSING = 'نام کاربری دیتابیس را وارد کنید.';
    public const NO_MYSQL = 'افزونه pdo_mysql روی این هاست فعال نیست و اتصال به دیتابیس ممکن نیست؛ به جایش فایل پشتیبان را بارگذاری کنید.';
    public const UNREACHABLE = 'اتصال به سرور دیتابیس برقرار نشد؛ آدرس و پورت را بررسی کنید و مطمئن شوید آن سرور اتصال از این هاست را می‌پذیرد (Remote MySQL).';
    public const DENIED = 'نام کاربری یا رمز دیتابیس پذیرفته نشد.';
    public const NO_ACCESS = 'این کاربر به این دیتابیس دسترسی ندارد.';
    public const UNKNOWN_DATABASE = 'دیتابیسی با این نام روی این سرور نیست.';
    public const EMPTY_DATABASE = 'این دیتابیس هیچ جدولی ندارد.';
    public const CONNECTION_LOST = 'خواندن دیتابیس ربات قبلی نیمه‌کاره ماند (%s)؛ اتصال را بررسی کنید و انتقال را از نو شروع کنید.';
    public const NOT_THIS_BOT = 'این داده‌ها مال %s نیست؛ جدول‌هایی که این ربات دارد پیدا نشد (%s).';
    /** The data has the bot's tables, and marks of a bot no migrator reads (one of its kin). */
    public const NOT_ITS = 'این داده‌ها مال %s نیست.';
    /**
     * The data is another bot's, one an import reads too (%1$s: that bot, %2$s: the one picked): the import has failed,
     * its report's «انتقال تازه» starts another.
     */
    public const ANOTHER_BOT = 'این داده‌های %1$s است، نه %2$s؛ با «انتقال تازه» از نو شروع کنید و این بار %1$s را انتخاب کنید.';
    /** A data-only export: its INSERTs name no columns and no CREATE TABLE says them (%s: a few of those tables). */
    public const NO_STRUCTURE = 'این فایل فقط داده‌های جدول‌ها را دارد، بدون ساختارشان (%s)؛ پشتیبان را دوباره با ساختار بگیرید (در phpMyAdmin گزینه «ساختار و داده» یا Structure and data)، یا پشتیبان خود ربات قبلی را بارگذاری کنید.';
    public const UNKNOWN_MIGRATOR = 'ربات قبلی را از فهرست انتخاب کنید.';
    public const BUSY = 'یک انتقال دیگر در جریان است؛ اول آن را تمام یا لغو کنید.';
    public const NOT_NOW = 'این انتقال دیگر در این مرحله نیست؛ وضعیت تازه‌اش را ببینید.';
    public const STILL_OPEN = 'این انتقال هنوز تمام نشده و گزارشش حذف نمی‌شود؛ اگر آن را نمی‌خواهید، اول «لغو انتقال» را بزنید.';
    /** An import read by an earlier version: its staged copy lacks what this one reads (Imports::readBefore()). */
    public const READ_BEFORE = 'این انتقال با نسخه قبلی فروشگاه خوانده شده و چیزهایی که این نسخه منتقل می‌کند در آن خوانده نشده؛ پشتیبان را با «انتقال تازه» دوباره بخوانید (اگر این انتقال هنوز باز است، اول «لغو انتقال» را بزنید). آنچه تا اینجا آمده دوباره نمی‌آید.';

    public static function on(string $field, string $message): ValidationException
    {
        return ValidationException::on($field, $message);
    }
}
