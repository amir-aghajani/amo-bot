<?php

declare(strict_types=1);

// Read by WholeTextPatternRuleTest, line by line; never run.

return static function (string $text, string $name): array {
    return [
        // Reported: `$` is where the pattern can end.
        preg_match('/^[a-z]+$/', $text),
        preg_match('~^https://\S+$~i', $text),
        preg_match('#/(api|login)(/|$)#i', $text),
        preg_match('/^(?:a$|b)/', $text),
        preg_replace('/[?#].*$/s', '', $text),
        preg_match('/^' . preg_quote($name, '/') . '$/', $text),
        preg_match("/^{$name}:\\d+$/u", $text),
        preg_replace(['/^\s+/', '/\s+$/'], '', $text),
        ['pattern' => '/^[$]\\\\$/'],

        // Not reported: the very end, the end of each line, a dollar sign.
        preg_match('/^[a-z]+\z/', $text),
        preg_match('/^[a-z]+$/D', $text),
        preg_match('/^' . $name . '$/Du', $text),
        preg_match_all('/^\w+$/m', $text),
        preg_match('/^\^x\$/', $text),
        preg_match('/^[A-Za-z0-9_$]/', $text),
        preg_match('/^[]$]/', $text),
        preg_replace('/(\d+)/', '$1', $text),
        sprintf('%1$s of %2$s%%', $text, $name),
        '/plans/' . $name . '/price$',
        'costs 5$',
    ];
};
