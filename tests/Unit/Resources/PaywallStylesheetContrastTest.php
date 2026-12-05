<?php

declare(strict_types=1);

/*
 * This file is part of the TYPO3 extension "x402_paywall" by webconsulting.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 */

namespace Webconsulting\X402Paywall\Tests\Unit\Resources;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * The text colours of the 402 page hold WCAG 2.2 AA (4.5:1) on the background
 * they are read on, in the light and the dark palette of paywall.css.
 *
 * An accessibility crawl found the price badge at 3.6:1 and the network id,
 * thinned with opacity, at 2.7:1.
 */
final class PaywallStylesheetContrastTest extends UnitTestCase
{
    private const string STYLESHEET = __DIR__ . '/../../../Resources/Public/Css/paywall.css';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textPairs(): iterable
    {
        yield 'page text' => ['--x402-text', '--x402-bg'];
        yield 'page text on card' => ['--x402-text', '--x402-card-bg'];
        yield 'muted text' => ['--x402-muted', '--x402-bg'];
        yield 'muted text on card (network, footer)' => ['--x402-muted', '--x402-card-bg'];
        yield 'price badge and info box' => ['--x402-accent', '--x402-accent-bg'];
        yield 'error box' => ['--x402-error', '--x402-error-bg'];
    }

    #[Test]
    #[DataProvider('textPairs')]
    public function textHoldsAaInBothPalettes(string $foreground, string $background): void
    {
        foreach (['light' => $this->palette(false), 'dark' => $this->palette(true)] as $scheme => $palette) {
            $ratio = $this->contrast($palette[$foreground], $palette[$background]);
            self::assertGreaterThanOrEqual(4.5, round($ratio, 2), sprintf('%s on %s in the %s palette: %.2f:1', $foreground, $background, $scheme, $ratio));
        }
    }

    #[Test]
    public function payButtonLabelHoldsAa(): void
    {
        $palette = $this->palette(false);
        self::assertGreaterThanOrEqual(4.5, round($this->contrast('#ffffff', $palette['--x402-primary']), 2));
        self::assertGreaterThanOrEqual(4.5, round($this->contrast('#ffffff', $palette['--x402-primary-hover']), 2));
    }

    #[Test]
    public function noTextIsThinnedWithOpacity(): void
    {
        $css = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents(self::STYLESHEET));
        preg_match_all('/([^{}]+)\{([^}]*)\}/', $css, $rules, PREG_SET_ORDER);
        foreach ($rules as [, $selector, $body]) {
            if (preg_match('/(^|;)\s*opacity\s*:\s*0?\.\d+/', $body) === 1) {
                self::assertStringContainsString(':disabled', $selector, trim($selector) . ' thins its text with opacity');
            }
        }
    }

    /**
     * @return array<string, string> custom property => #rrggbb
     */
    private function palette(bool $dark): array
    {
        $css = (string)file_get_contents(self::STYLESHEET);
        self::assertSame(1, preg_match('/:root\s*\{([^}]*)\}/', $css, $light));
        $palette = $this->declarations($light[1]);
        if ($dark) {
            self::assertSame(1, preg_match('/prefers-color-scheme:\s*dark\)\s*\{\s*:root\s*\{([^}]*)\}/', $css, $darkBlock));
            $palette = array_merge($palette, $this->declarations($darkBlock[1]));
        }

        return $palette;
    }

    /**
     * @return array<string, string>
     */
    private function declarations(string $block): array
    {
        preg_match_all('/(--x402-[a-z-]+)\s*:\s*(#[0-9a-fA-F]{6})\s*;/', $block, $matches, PREG_SET_ORDER);
        $values = [];
        foreach ($matches as [, $name, $value]) {
            $values[$name] = strtolower($value);
        }

        return $values;
    }

    private function contrast(string $a, string $b): float
    {
        $la = $this->luminance($a);
        $lb = $this->luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private function luminance(string $hex): float
    {
        $channels = array_map(
            static function (string $pair): float {
                $c = hexdec($pair) / 255;
                return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            },
            str_split(ltrim($hex, '#'), 2),
        );

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
