<?php

declare(strict_types=1);

namespace SslPlugin\View;

/**
 * Renders the plain PHP templates in templates/. Inside a template:
 *   $e($text)              escaped text, the only way text is printed
 *   $this->part('name', [...])   another template
 * Templates get data, never services: nothing in them talks to the Gateway, cPanel or the store.
 */
final class View
{
    /** @param array<string,mixed> $shared values every template sees (links, form guard, branding) */
    public function __construct(private readonly string $root, private array $shared = [])
    {
    }

    public static function e(mixed $text): string
    {
        return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /** @param array<string,mixed> $data */
    public function render(string $template, array $data = []): string
    {
        if (!preg_match('#^[a-z0-9_/-]+$#', $template)) {
            throw new \InvalidArgumentException('Bad template name.');
        }
        $file = $this->root . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('Template not found: ' . $template);
        }

        return (function (string $__file, array $__data): string {
            extract($__data, EXTR_SKIP);
            $e = static fn (mixed $text): string => View::e($text);
            ob_start();
            try {
                require $__file;
            } catch (\Throwable $error) {
                ob_end_clean();
                throw $error;
            }

            return (string)ob_get_clean();
        })->call($this, $file, $data + $this->shared);
    }

    /** @param array<string,mixed> $data */
    public function part(string $template, array $data = []): string
    {
        return $this->render('parts/' . $template, $data);
    }

    /** Day Month Year, the way the customer reads a date; '' for no date. */
    /** A period in months as people say it: "1 year", "2 years", "18 months"; '' when not known */
    public static function term(int $months): string
    {
        return match (true) {
            $months <= 0       => '',
            $months % 12 === 0 => ($months / 12) . ($months === 12 ? ' year' : ' years'),
            default            => $months . ($months === 1 ? ' month' : ' months'),
        };
    }

    public static function date(int|string|null $time): string
    {
        if ($time === null || $time === '' || $time === 0) {
            return '';
        }
        $stamp = is_int($time) ? $time : strtotime($time);

        return $stamp ? gmdate('j M Y', $stamp) : '';
    }
}
