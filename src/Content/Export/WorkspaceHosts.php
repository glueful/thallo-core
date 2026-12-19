<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Export;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Extensions\Contracts\Tenancy\TenantDomainAdministration;
use Symfony\Component\HttpFoundation\Request;
use Thallo\Contracts\Delivery\CanonicalPublicOriginResolver;

/**
 * The names this workspace is reached by, so that a link to one of them is known as a link to this site: the
 * address the request came to, the site's own, the workspace's canonical one and every domain it has. A name
 * too many only empties a link that went to this site anyway; one too few would let it go into a theme.
 */
final class WorkspaceHosts
{
    public function __construct(
        private readonly ApplicationContext $context,
        private readonly ?CanonicalPublicOriginResolver $origin = null,
        private readonly ?CurrentTenantResolver $tenant = null,
        private readonly ?TenantDomainAdministration $domains = null,
    ) {
    }

    /** @return list<string> in small letters, without a port */
    public function of(Request $request): array
    {
        $hosts = [$request->getHost(), self::host((string) config($this->context, 'app.urls.base', ''))];
        $defaults = config($this->context, 'tenancy.public_origin.default_hosts', []);
        foreach (is_array($defaults) ? $defaults : [] as $host) {
            $hosts[] = is_string($host) ? $host : '';
        }
        try {
            $hosts[] = self::host($this->origin?->currentOrigin($this->context) ?? '');
        } catch (\RuntimeException) {
            // No workspace was resolved: the others are all there is.
        }
        $tenant = $this->tenant?->tenantUuid($this->context) ?? '';
        if ($tenant !== '' && $this->domains !== null) {
            foreach ($this->domains->listDomains($this->context, $tenant) as $domain) {
                $hosts[] = is_string($domain['host'] ?? null) ? $domain['host'] : '';
            }
        }
        $hosts = array_filter(
            array_map(static fn (string $host): string => strtolower(trim($host)), $hosts),
            static fn (string $host): bool => $host !== '',
        );
        // A site's name with www. and without it is one site.
        foreach ($hosts as $host) {
            $hosts[] = str_starts_with($host, 'www.') ? substr($host, 4) : "www.{$host}";
        }
        return array_values(array_unique(array_filter($hosts, static fn (string $host): bool => $host !== '')));
    }

    private static function host(string $url): string
    {
        return (string) (parse_url($url, PHP_URL_HOST) ?? '');
    }
}
