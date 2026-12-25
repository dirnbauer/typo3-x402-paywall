<?php

declare(strict_types=1);

/*
 * This file is part of the TYPO3 extension "x402_paywall" by webconsulting.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 */

namespace Webconsulting\X402Paywall\Controller;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;

/**
 * Labels of the backend module (translation domain "x402_paywall.mod", locallang_mod.xlf)
 * in the language of the current backend user.
 */
final class ModuleLabels
{
    public const string DOMAIN = 'x402_paywall.mod';

    private ?LanguageService $languageService = null;
    private ?BackendUserAuthentication $cachedUser = null;
    private string $cachedUserLang = '';

    public function __construct(
        private readonly LanguageServiceFactory $languageServiceFactory,
    ) {}

    /**
     * @param array<array-key, mixed> $arguments
     */
    public function get(string $key, array $arguments = []): string
    {
        $label = (string)$this->languageService()->translate($key, self::DOMAIN, $arguments);

        return $label !== '' ? $label : $key;
    }

    private function languageService(): LanguageService
    {
        $rawUser = $GLOBALS['BE_USER'] ?? null;
        $user = $rawUser instanceof BackendUserAuthentication ? $rawUser : null;
        $rawLang = $user !== null ? ($user->user['lang'] ?? '') : '';
        $lang = is_string($rawLang) ? $rawLang : '';

        if ($this->languageService === null || $this->cachedUser !== $user || $this->cachedUserLang !== $lang) {
            $this->languageService = $this->languageServiceFactory->createFromUserPreferences($user);
            $this->cachedUser = $user;
            $this->cachedUserLang = $lang;
        }

        return $this->languageService;
    }
}
