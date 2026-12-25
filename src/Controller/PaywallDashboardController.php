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

use Doctrine\DBAL\ArrayParameterType;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Webconsulting\X402Paywall\Configuration\ConfigurationProvider;
use Webconsulting\X402Paywall\Configuration\PaywallConfiguration;
use Webconsulting\X402Paywall\Service\PaymentLogger;
use Webconsulting\X402Paywall\Service\ReportingPeriod;
use Webconsulting\X402Paywall\Utility\ScalarValue;

/**
 * "x402 Paywall > Dashboard": revenue, settlement states, recent payments and the paywall
 * configuration of every site, with the mistakes that keep payments from working.
 */
#[AsController]
final readonly class PaywallDashboardController
{
    public const string ROUTE = 'web_x402_paywall_dashboard';

    private const int RECENT_TRANSACTIONS = 20;
    private const int TOP_PAGES = 10;

    public function __construct(
        private ModuleTemplateFactory $moduleTemplateFactory,
        private PaymentLogger $paymentLogger,
        private SiteFinder $siteFinder,
        private ConfigurationProvider $configurationProvider,
        private UriBuilder $uriBuilder,
        private ModuleLabels $labels,
        private ConnectionPool $connectionPool,
    ) {}

    public function mainAction(ServerRequestInterface $request): ResponseInterface
    {
        $title = $this->labels->get('dashboard.title');
        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle($title);
        $view->makeDocHeaderModuleMenu();
        $view->getDocHeaderComponent()->setShortcutContext(self::ROUTE, $title);

        $periods = [];
        foreach (ReportingPeriod::cases() as $period) {
            $periods[] = [
                'label' => $this->labels->get($period->label()),
                'revenue' => $this->paymentLogger->getRevenueByCurrency($period->since()),
            ];
        }

        $configuredSites = array_values(array_filter(
            $this->siteFinder->getAllSites(),
            static fn(Site $site): bool => is_array($site->getConfiguration()['x402_paywall'] ?? null),
        ));
        $recentTransactionRows = $this->paymentLogger->getRecentTransactions(self::RECENT_TRANSACTIONS);
        $topPageRows = $this->paymentLogger->getTopPages(self::TOP_PAGES, ReportingPeriod::Last30Days->since());

        $pageTitles = $this->loadPageTitles($this->collectNeededPageUids($configuredSites, $recentTransactionRows, $topPageRows));

        $view->assignMultiple([
            'periods' => $periods,
            'statusCounts' => $this->paymentLogger->countByStatus(ReportingPeriod::Last30Days->since()),
            'sites' => $this->siteSummaries($configuredSites, $pageTitles),
            'recentTransactions' => array_map(
                static fn(array $row): array => self::transaction($row, $pageTitles),
                $recentTransactionRows,
            ),
            'topPages' => array_map(
                static fn(array $row): array => self::topPage($row, $pageTitles),
                $topPageRows,
            ),
            'simulatorUri' => (string)$this->uriBuilder->buildUriFromRoute(PaywallSimulatorController::ROUTE),
            'dateFormat' => ScalarValue::string($GLOBALS['TYPO3_CONF_VARS']['SYS']['ddmmyy'] ?? null, 'd-m-y')
                . ' ' . ScalarValue::string($GLOBALS['TYPO3_CONF_VARS']['SYS']['hhmm'] ?? null, 'H:i'),
        ]);

        return $view->renderResponse('Dashboard/Main');
    }

    /**
     * Sites with an "x402_paywall" block in their configuration.
     *
     * @param list<Site> $sites
     * @param array<int, string> $pageTitles
     * @return list<array<string, mixed>>
     */
    private function siteSummaries(array $sites, array $pageTitles): array
    {
        $summaries = [];
        foreach ($sites as $site) {
            $config = $this->configurationProvider->getForSite($site);
            $summaries[] = [
                'identifier' => $site->getIdentifier(),
                'title' => self::siteTitle($site, $pageTitles),
                'base' => (string)$site->getBase(),
                'enabled' => $config->enabled,
                'active' => $config->isValid(),
                'network' => $config->getNetworkLabel(),
                'caip2' => $config->getCaip2NetworkId(),
                'price' => $config->defaultPrice,
                'currency' => $config->currency,
                'wallet' => $config->walletAddress,
                'facilitatorHost' => ScalarValue::string(parse_url($config->facilitatorUrl, PHP_URL_HOST), $config->facilitatorUrl),
                'cdp' => $config->usesCdpAuthentication(),
                'legacyV1' => $config->legacyV1,
                'problems' => array_map(fn(string $problem): string => $this->labels->get('problem.' . $problem), $config->getProblems()),
                'simulatorUri' => (string)$this->uriBuilder->buildUriFromRoute(PaywallSimulatorController::ROUTE, ['site' => $site->getIdentifier()]),
            ];
        }

        return $summaries;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string> $pageTitles
     * @return array<string, mixed>
     */
    private static function transaction(array $row, array $pageTitles): array
    {
        $network = ScalarValue::string($row['network'] ?? null);
        $transaction = ScalarValue::string($row['tx_hash'] ?? null);
        $payer = ScalarValue::string($row['payer_address'] ?? null);
        $pageUid = ScalarValue::int($row['page_uid'] ?? null);

        return [
            'uid' => ScalarValue::int($row['uid'] ?? null),
            'time' => ScalarValue::int($row['crdate'] ?? null),
            'pageUid' => $pageUid,
            'pageTitle' => $pageTitles[$pageUid] ?? '',
            'amount' => ScalarValue::string($row['amount'] ?? null),
            'currency' => ScalarValue::string($row['currency'] ?? null),
            'network' => PaywallConfiguration::networkLabel($network),
            'transaction' => $transaction,
            'transactionShort' => self::shorten($transaction),
            'transactionUrl' => PaywallConfiguration::transactionUrl($network, $transaction),
            'payer' => $payer,
            'payerShort' => self::shorten($payer),
            'status' => ScalarValue::string($row['status'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string> $pageTitles
     * @return array{uid: int, title: string, transactions: int, revenue: string}
     */
    private static function topPage(array $row, array $pageTitles): array
    {
        $uid = ScalarValue::int($row['page_uid'] ?? null);

        return [
            'uid' => $uid,
            'title' => $pageTitles[$uid] ?? '',
            'transactions' => ScalarValue::int($row['transactions'] ?? null),
            'revenue' => rtrim(rtrim(number_format(ScalarValue::float($row['revenue'] ?? null), 6, '.', ''), '0'), '.'),
        ];
    }

    /**
     * @param array<int, string> $pageTitles
     */
    private static function siteTitle(Site $site, array $pageTitles): string
    {
        $websiteTitle = ScalarValue::string($site->getConfiguration()['websiteTitle'] ?? null);

        return $websiteTitle !== '' ? $websiteTitle : ($pageTitles[$site->getRootPageId()] ?? '');
    }

    /**
     * @param list<Site> $sites
     * @param list<array<string, mixed>> $recentTransactions
     * @param list<array<string, mixed>> $topPages
     * @return list<int>
     */
    private function collectNeededPageUids(array $sites, array $recentTransactions, array $topPages): array
    {
        $uids = [];
        foreach ($sites as $site) {
            if (ScalarValue::string($site->getConfiguration()['websiteTitle'] ?? null) === '' && $site->getRootPageId() > 0) {
                $uids[$site->getRootPageId()] = $site->getRootPageId();
            }
        }
        foreach ($recentTransactions as $row) {
            $uid = ScalarValue::int($row['page_uid'] ?? null);
            if ($uid > 0) {
                $uids[$uid] = $uid;
            }
        }
        foreach ($topPages as $row) {
            $uid = ScalarValue::int($row['page_uid'] ?? null);
            if ($uid > 0) {
                $uids[$uid] = $uid;
            }
        }

        return array_values($uids);
    }

    /**
     * @param list<int> $uids
     * @return array<int, string>
     */
    private function loadPageTitles(array $uids): array
    {
        if ($uids === []) {
            return [];
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class));

        $rows = $queryBuilder
            ->select('uid', 'title')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->in(
                    'uid',
                    $queryBuilder->createNamedParameter($uids, ArrayParameterType::INTEGER),
                ),
            )
            ->executeQuery()
            ->fetchAllAssociative();

        $titles = [];
        foreach ($rows as $row) {
            $uid = ScalarValue::int($row['uid'] ?? null);
            if ($uid > 0) {
                $titles[$uid] = ScalarValue::string($row['title'] ?? null);
            }
        }

        return $titles;
    }

    /**
     * "0x1234…cdef" for long hashes and addresses.
     */
    private static function shorten(string $value): string
    {
        return strlen($value) > 14 ? substr($value, 0, 6) . '…' . substr($value, -4) : $value;
    }
}
