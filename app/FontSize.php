<?php
declare(strict_types=1);

/**
 * UI-01 字号可调 / Ukuran huruf (docs/任务卡-字号与连续审批.md).
 *
 * One setting per account (users.font_size), so it follows the person to any
 * device. 'std' is today's look and the default: an account that never touches
 * it gets exactly the same HTML as before (no class on <html>).
 *
 * How it scales: every size in app.css (139 font-size rules, paddings, widths)
 * and in the views' inline styles is in px, so changing the base font would
 * move nothing. Instead the larger sizes put a class on <html> and app.css
 * applies CSS zoom to the screen layout — text, tables, buttons and forms grow
 * together, no existing rule is rewritten. Zoom sits inside @media screen, and
 * the printed documents (invoice / DO / CO) are their own pages without the
 * layout, so print is untouched.
 */
final class FontSize
{
    /** key => zoom factor over the 14px base (16px / 18px). */
    public const SIZES = ['std' => 1.0, 'lg' => 16 / 14, 'xl' => 18 / 14];

    public static function ensure_schema(PDO $pdo): void
    {
        $cols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('font_size', $cols, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN font_size TEXT NOT NULL DEFAULT 'std'");
        }
    }

    public static function valid(string $size): bool
    {
        return isset(self::SIZES[$size]);
    }

    /** The account's size; anything unknown or missing is the standard size. */
    public static function of(?array $user): string
    {
        $s = (string) ($user['font_size'] ?? 'std');
        return self::valid($s) ? $s : 'std';
    }

    /** Class for <html>: '' for the standard size, so the page stays byte-identical. */
    public static function html_class(?array $user): string
    {
        $s = self::of($user);
        return $s === 'std' ? '' : 'fs-' . $s;
    }

    public static function label(string $size): string
    {
        return t('fs_' . $size);
    }

    /**
     * Save a size on one account. Returns the previous size, or null when
     * nothing changed (unknown size, or already that size).
     */
    public static function set(PDO $pdo, int $userId, string $size): ?string
    {
        if (!self::valid($size)) {
            return null;
        }
        $st = $pdo->prepare('SELECT font_size FROM users WHERE id = ?');
        $st->execute([$userId]);
        $old = $st->fetchColumn();
        if ($old === false) {
            return null;
        }
        $old = self::valid((string) $old) ? (string) $old : 'std';
        if ($old === $size) {
            return null;
        }
        $pdo->prepare('UPDATE users SET font_size = ? WHERE id = ?')->execute([$size, $userId]);
        return $old;
    }
}
