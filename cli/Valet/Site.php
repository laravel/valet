<?php

namespace Valet;

use Composer\Semver\Semver;
use DateTime;
use DomainException;
use Illuminate\Support\Collection;
use PhpFpm;
use UnexpectedValueException;

class Site
{
    public function __construct(public Brew $brew, public Configuration $config, public CommandLine $cli, public Filesystem $files) {}

    /**
     * Get the name of the site.
     */
    private function getSiteLinkName(?string $name): string
    {
        if (! is_null($name)) {
            return $name;
        }

        if (is_string($link = $this->getLinkNameByCurrentDir())) {
            return $link;
        }

        throw new DomainException(basename(getcwd()).' is not linked.');
    }

    /**
     * Get link name based on the current directory.
     */
    private function getLinkNameByCurrentDir(): ?string
    {
        $count = count($links = $this->links()->where('path', getcwd()));

        if ($count == 1) {
            return $links->shift()['site'];
        }

        if ($count > 1) {
            throw new DomainException("There are {$count} links related to the current directory, please specify the name: valet unlink <name>.");
        }

        return null;
    }

    /**
     * Get the real hostname for the given path, checking links.
     */
    public function host(string $path): ?string
    {
        foreach ($this->files->scandir($this->sitesPath()) as $link) {
            if ($path === realpath($this->sitesPath($link))) {
                return $link;
            }
        }

        return basename($path);
    }

    /**
     * Link the current working directory with the given name.
     */
    public function link(string $target, string $link): string
    {
        $this->files->ensureDirExists(
            $linkPath = $this->sitesPath(), user()
        );

        $this->config->prependPath($linkPath);

        $this->files->symlinkAsUser($target, $linkPath.'/'.$link);

        return $linkPath.'/'.$link;
    }

    /**
     * Pretty print out all links in Valet.
     */
    public function links(): Collection
    {
        $certsPath = $this->certificatesPath();

        $this->files->ensureDirExists($certsPath, user());

        $certs = $this->getCertificates($certsPath);

        return $this->getSites($this->sitesPath(), $certs);
    }

    /**
     * Pretty print out all parked links in Valet.
     */
    public function parked(): Collection
    {
        $certs = $this->getCertificates();

        $links = $this->getSites($this->sitesPath(), $certs);

        $config = $this->config->read();
        $parkedLinks = collect();
        foreach (array_reverse($config['paths']) as $path) {
            if ($path === $this->sitesPath()) {
                continue;
            }

            // Only merge on the parked sites that don't interfere with the linked sites
            $sites = $this->getSites($path, $certs)->filter(function ($site, $key) use ($links) {
                return ! $links->has($key);
            });

            $parkedLinks = $parkedLinks->merge($sites);
        }

        return $parkedLinks;
    }

    /**
     * Get all sites which are proxies (not Links, and contain proxy_pass directive).
     */
    public function proxies(): Collection
    {
        $dir = $this->nginxPath();
        $tld = $this->config->read()['tld'];
        $links = $this->links();
        $certs = $this->getCertificates();

        if (! $this->files->exists($dir)) {
            return collect();
        }

        $proxies = collect($this->files->scandir($dir))
            ->filter(function ($site, $key) use ($tld) {
                // keep sites that match our TLD
                return ends_with($site, '.'.$tld);
            })->map(function ($site, $key) use ($tld) {
                // remove the TLD suffix for consistency
                return str_replace('.'.$tld, '', $site);
            })->reject(function ($site, $key) use ($links) {
                return $links->has($site);
            })->mapWithKeys(function ($site) {
                $host = $this->getProxyHostForSite($site) ?: '(other)';

                return [$site => $host];
            })->reject(function ($host, $site) {
                // If proxy host is null, it may be just a normal SSL stub, or something else; either way we exclude it from the list
                return $host === '(other)';
            })->map(function ($host, $site) use ($certs, $tld) {
                $secured = $certs->has($site);
                $url = ($secured ? 'https' : 'http').'://'.$site.'.'.$tld;

                return [
                    'site' => $site,
                    'secured' => $secured ? ' X' : '',
                    'url' => $url,
                    'path' => $host,
                ];
            });

        return $proxies;
    }

    /**
     * Get the site URL from a directory if it's a valid Valet site.
     */
    public function getSiteUrl(string $directory): string
    {
        $config = $this->config->read();
        $tld = $config['tld'];
        $name = $this->normalizeSiteName($directory, $tld);

        if (! $resolved = $this->resolveSite($name, $config)) {
            throw new DomainException("The [{$name}] site could not be found in Valet's site list.");
        }

        return $resolved['name'].'.'.$tld;
    }

    /**
     * Normalize a given site name by resolving '.' / './' and stripping the TLD.
     */
    public function normalizeSiteName(string $siteName, ?string $tld = null): string
    {
        $tld = $tld ?? $this->config->read()['tld'];

        if ($siteName === '.' || $siteName === './') {
            $siteName = $this->host(getcwd());
        }

        if (ends_with(strtolower($siteName), '.'.strtolower($tld))) {
            $siteName = substr($siteName, 0, -(strlen('.'.$tld)));
        }

        return $siteName;
    }

    /**
     * Get the path for a given site name.
     */
    public function getSitePath(string $siteName): ?string
    {
        $config = $this->config->read();

        return $this->resolveSite(
            $this->normalizeSiteName($siteName, $config['tld']),
            $config
        )['path'] ?? null;
    }

    /**
     * Resolve an already-normalized site name to its directory path and canonical matched name.
     *
     * @return array{path: string, name: string}|null
     */
    public function resolveSite(string $siteName, ?array $config = null): ?array
    {
        if ($siteName === '' || $siteName === '.' || $siteName === '..' || str_contains($siteName, '/')) {
            return null;
        }

        $config = $config ?? $this->config->read();

        // 1. Direct match (exact or case-insensitive)
        if ($resolved = $this->resolveDirectSite($siteName, $config)) {
            return $resolved;
        }

        // 2. Subdomain fallback matching parent site (e.g. api.my-site -> my-site)
        if (str_contains($siteName, '.')) {
            $parentName = Server::domainFromSiteName($siteName);
            if ($parentName === '') {
                return null;
            }

            $subdomain = substr($siteName, 0, -strlen('.'.$parentName));
            if ($subdomain === '' || in_array('', explode('.', $subdomain), true)) {
                return null;
            }

            if ($parent = $this->resolveDirectSite($parentName, $config)) {
                return [
                    'path' => $parent['path'],
                    'name' => strtolower($subdomain).'.'.$parent['name'],
                ];
            }
        }

        return null;
    }

    /**
     * Resolve a site name directly within linked and parked directories.
     *
     * @return array{path: string, name: string}|null
     */
    protected function resolveDirectSite(string $siteName, array $config): ?array
    {
        // 1. Check linked sites in ~/.config/valet/Sites
        if ($resolved = $this->resolveSiteInDirectory($this->sitesPath(), $siteName)) {
            return $resolved;
        }

        // 2. Check parked paths, in the same order the server resolves them
        foreach ($config['paths'] as $path) {
            if ($path === $this->sitesPath()) {
                continue;
            }

            if ($resolved = $this->resolveSiteInDirectory($path, $siteName)) {
                return $resolved;
            }
        }

        return null;
    }

    /**
     * Resolve a site entry inside a linked or parked directory, matching case-insensitively like Server::sitePath().
     *
     * @return array{path: string, name: string}|null
     */
    protected function resolveSiteInDirectory(string $directory, string $siteName): ?array
    {
        $needle = strtolower($siteName);

        // 1. Direct candidate check (exact match or case-insensitive filesystem)
        if ($resolved = $this->resolveCandidatePath($directory.'/'.$siteName)) {
            $canonicalName = $siteName;
            $canonicalPath = $resolved;

            if ($this->files->isDir($directory)) {
                foreach ($this->files->scandir($directory) as $entry) {
                    if (strtolower($entry) === $needle) {
                        $canonicalName = $entry;
                        $canonicalPath = $this->resolveCandidatePath($directory.'/'.$entry) ?? $resolved;
                        break;
                    }
                }
            }

            return ['path' => $canonicalPath, 'name' => $canonicalName];
        }

        // 2. Scan directory entries for case-insensitive match on case-sensitive filesystems
        if (! $this->files->isDir($directory)) {
            return null;
        }

        foreach ($this->files->scandir($directory) as $entry) {
            if ($entry !== $siteName && strtolower($entry) === $needle) {
                if ($resolved = $this->resolveCandidatePath($directory.'/'.$entry)) {
                    return ['path' => $resolved, 'name' => $entry];
                }
            }
        }

        return null;
    }

    /**
     * Resolve a candidate site link or directory to its real path if valid.
     */
    protected function resolveCandidatePath(string $candidate): ?string
    {
        if ($this->files->isLink($candidate)) {
            $target = $this->files->readLink($candidate);

            return $this->files->isDir($target) ? $this->files->realpath($target) : null;
        }

        if ($this->files->isDir($candidate)) {
            return $this->files->realpath($candidate);
        }

        return null;
    }

    /**
     * Identify whether a site is for a proxy by reading the host name from its config file.
     */
    public function getProxyHostForSite(string $site, ?string $configContents = null): ?string
    {
        $siteConf = $configContents ?: $this->getSiteConfigFileContents($site);

        if (empty($siteConf)) {
            return null;
        }

        $host = null;
        if (preg_match('~proxy_pass\s+(?<host>https?://.*)\s*;~', $siteConf, $patterns)) {
            $host = trim($patterns['host']);
        }

        return $host;
    }

    /**
     * Get the contents of the configuration for the given site.
     */
    public function getSiteConfigFileContents(string $site, ?string $suffix = null): ?string
    {
        $config = $this->config->read();
        $suffix = $suffix ?: '.'.$config['tld'];
        $file = str_replace($suffix, '', $site).$suffix;

        return $this->files->exists($this->nginxPath($file)) ? $this->files->get($this->nginxPath($file)) : null;
    }

    /**
     * Get all certificates from config folder.
     */
    public function getCertificates(?string $path = null): Collection
    {
        $path = $path ?: $this->certificatesPath();

        $this->files->ensureDirExists($path, user());

        $config = $this->config->read();

        return collect($this->files->scandir($path))->filter(function ($value, $key) {
            return ends_with($value, '.crt');
        })->map(function ($cert) use ($config) {
            $certWithoutSuffix = substr($cert, 0, -4);
            $trimToString = '.';

            // If we have the cert ending in our tld strip that tld specifically
            // if not then just strip the last segment for  backwards compatibility.
            if (ends_with($certWithoutSuffix, $config['tld'])) {
                $trimToString .= $config['tld'];
            }

            return substr($certWithoutSuffix, 0, strrpos($certWithoutSuffix, $trimToString));
        })->flip();
    }

    /**
     * Get list of sites and return them formatted
     * Will work for symlink and normal site paths.
     */
    public function getSites(string $path, Collection $certs): Collection
    {
        $config = $this->config->read();

        $this->files->ensureDirExists($path, user());

        return collect($this->files->scandir($path))->mapWithKeys(function ($site) use ($path) {
            $sitePath = $path.'/'.$site;

            if ($this->files->isLink($sitePath)) {
                $realPath = $this->files->readLink($sitePath);
            } else {
                $realPath = $this->files->realpath($sitePath);
            }

            return [$site => $realPath];
        })->filter(function ($path) {
            return $this->files->isDir($path);
        })->map(function ($path, $site) use ($certs, $config) {
            $secured = $certs->has($site);
            $url = ($secured ? 'https' : 'http').'://'.$site.'.'.$config['tld'];
            $phpVersion = $this->getPhpVersion($site.'.'.$config['tld']);

            return [
                'site' => $site,
                'secured' => $secured ? ' X' : '',
                'url' => $url,
                'path' => $path,
                'phpVersion' => $phpVersion,
            ];
        });
    }

    /**
     * Unlink the given symbolic link.
     */
    public function unlink(?string $name = null): string
    {
        $name = $this->getSiteLinkName($name);

        if ($this->files->exists($path = $this->sitesPath($name))) {
            $this->files->unlink($path);
        }

        return $name;
    }

    /**
     * Remove all broken symbolic links.
     */
    public function pruneLinks(): void
    {
        if (! $this->files->isDir(VALET_HOME_PATH)) {
            return;
        }

        $this->files->ensureDirExists($this->sitesPath(), user());

        $this->files->removeBrokenLinksAt($this->sitesPath());
    }

    /**
     * Get the PHP version for the given site.
     */
    public function getPhpVersion(string $url): string
    {
        $defaultPhpVersion = $this->brew->linkedPhp();
        $phpVersion = PhpFpm::normalizePhpVersion($this->customPhpVersion($url));
        if (empty($phpVersion)) {
            $phpVersion = PhpFpm::normalizePhpVersion($defaultPhpVersion);
        }

        return $phpVersion;
    }

    /**
     * Resecure all currently secured sites with a fresh configuration.
     *
     * There are only two supported values: tld and loopback
     * And those must be submitted in pairs else unexpected results may occur.
     * eg: both $old and $new should contain the same indexes.
     */
    public function resecureForNewConfiguration(array $old, array $new): void
    {
        if (! $this->files->exists($this->certificatesPath())) {
            return;
        }

        $secured = $this->secured();

        $defaultTld = $this->config->read()['tld'];
        $oldTld = ! empty($old['tld']) ? $old['tld'] : $defaultTld;
        $tld = ! empty($new['tld']) ? $new['tld'] : $defaultTld;

        $defaultLoopback = $this->config->read()['loopback'];
        $oldLoopback = ! empty($old['loopback']) ? $old['loopback'] : $defaultLoopback;
        $loopback = ! empty($new['loopback']) ? $new['loopback'] : $defaultLoopback;

        foreach ($secured as $url) {
            $newUrl = str_replace('.'.$oldTld, '.'.$tld, $url);
            $siteConf = $this->getSiteConfigFileContents($url, '.'.$oldTld);

            if (! empty($siteConf) && str_starts_with($siteConf, '# valet stub: secure.proxy.valet.conf')) {
                // proxy config
                $this->unsecure($url);
                $this->secure(
                    $newUrl,
                    $this->replaceOldLoopbackWithNew(
                        $this->replaceOldDomainWithNew($siteConf, $url, $newUrl),
                        $oldLoopback,
                        $loopback
                    )
                );
            } else {
                // normal config
                $this->unsecure($url);
                $this->secure($newUrl);
            }
        }
    }

    /**
     * Parse Nginx site config file contents to swap old domain to new.
     */
    public function replaceOldDomainWithNew(string $siteConf, string $old, string $new): string
    {
        $lookups = [];
        $lookups[] = '~server_name .*;~';
        $lookups[] = '~error_log .*;~';
        $lookups[] = '~ssl_certificate_key .*;~';
        $lookups[] = '~ssl_certificate .*;~';

        foreach ($lookups as $lookup) {
            preg_match($lookup, $siteConf, $matches);
            foreach ($matches as $match) {
                $replaced = str_replace($old, $new, $match);
                $siteConf = str_replace($match, $replaced, $siteConf);
            }
        }

        return $siteConf;
    }

    /**
     * Parse Nginx site config file contents to swap old loopback address to new.
     */
    public function replaceOldLoopbackWithNew(string $siteConf, string $old, string $new): string
    {
        $shouldComment = $new === VALET_LOOPBACK;

        $lookups = [];
        $lookups[] = '~#?listen .*:80; # valet loopback~';
        $lookups[] = '~#?listen .*:443 ssl; # valet loopback~';
        $lookups[] = '~#?listen .*:60; # valet loopback~';

        foreach ($lookups as $lookup) {
            preg_match($lookup, $siteConf, $matches);
            foreach ($matches as $match) {
                $replaced = str_replace($old, $new, $match);

                if ($shouldComment && ! str_starts_with($replaced, '#')) {
                    $replaced = '#'.$replaced;
                }

                if (! $shouldComment) {
                    $replaced = ltrim($replaced, '#');
                }

                $siteConf = str_replace($match, $replaced, $siteConf);
            }
        }

        return $siteConf;
    }

    /**
     * Get all of the URLs that are currently secured.
     */
    public function secured(): array
    {
        return collect($this->files->scandir($this->certificatesPath()))
            ->filter(function ($file) {
                return ends_with($file, ['.key', '.csr', '.crt', '.conf']);
            })->map(function ($file) {
                return str_replace(['.key', '.csr', '.crt', '.conf'], '', $file);
            })->unique()->values()->all();
    }

    /**
     * Get all of the URLs with expiration dates that are currently secured.
     */
    public function securedWithDates($ca = false): array
    {
        $sites = collect($this->secured())->map(function ($site) {
            $filePath = $this->certificatesPath().'/'.$site.'.crt';

            $expiration = $this->cli->run('openssl x509 -enddate -noout -in '.escapeshellarg($filePath));

            $expiration = str_replace('notAfter=', '', $expiration);

            return [
                'site' => $site,
                'exp' => new DateTime($expiration),
            ];
        })->unique()->values();

        if ($ca) {
            $filePath = $this->caPath('LaravelValetCASelfSigned.pem');

            $expiration = $this->cli->run("openssl x509 -enddate -noout -in $filePath");

            $expiration = str_replace('notAfter=', '', $expiration);

            $sites->prepend([
                'site' => 'Certificate Authority',
                'exp' => new DateTime($expiration),
            ]);
        }

        return $sites->all();
    }

    public function isSecured(string $site): bool
    {
        $tld = $this->config->read()['tld'];

        return in_array($site.'.'.$tld, $this->secured());
    }

    /**
     * Secure the given host with TLS.
     *
     * @param  string|null  $siteConf  pregenerated Nginx config file contents
     * @param  int  $certificateExpireInDays  The number of days the self signed certificate is valid.
     *                                        Certificates SHOULD NOT have a validity period greater than 397 days.
     * @param  int  $caExpireInYears  The number of years the self signed certificate authority is valid.
     *
     * @see https://github.com/cabforum/servercert/blob/main/docs/BR.md
     */
    public function secure(string $url, ?string $siteConf = null, int $certificateExpireInDays = 396, int $caExpireInYears = 20): void
    {
        // Extract in order to later preserve custom PHP version config when securing
        $phpVersion = $this->customPhpVersion($url);

        // Create the CA if it doesn't exist.
        // If the user cancels the trust operation, the old certificate will not be removed.
        $this->files->ensureDirExists($this->caPath(), user());
        $caExpireInDate = (new DateTime)->diff(new DateTime("+{$caExpireInYears} years"));
        $this->createCa($caExpireInDate->format('%a'));

        $this->unsecure($url);

        $this->files->ensureDirExists($this->certificatesPath(), user());

        $this->files->ensureDirExists($this->nginxPath(), user());

        $this->createCertificate($url, $certificateExpireInDays);

        $siteConf = $this->buildSecureNginxServer($url, $siteConf);

        // If the user had isolated the PHP version for this site, swap out .sock file
        if ($phpVersion) {
            $siteConf = $this->replaceSockFile($siteConf, $phpVersion);
        }

        $this->files->putAsUser($this->nginxPath($url), $siteConf);
    }

    /**
     * Renews all domains with a trusted TLS certificate.
     */
    public function renew($expireIn = 368, $ca = false): void
    {
        if ($ca) {
            $this->removeCa();
        }
        collect($this->securedWithDates())->each(function ($row) use ($expireIn) {
            $url = $this->domain($row['site']);

            $this->secure($url, null, $expireIn);

            info('The ['.$url.'] site has been secured with a fresh TLS certificate.');
        });
    }

    /**
     * If CA and root certificates are nonexistent, create them and trust the root cert.
     *
     * @param  int  $caExpireInDays  The number of days the self signed certificate authority is valid.
     */
    public function createCa(int $caExpireInDays): void
    {
        $caPemPath = $this->caPath('LaravelValetCASelfSigned.pem');
        $caKeyPath = $this->caPath('LaravelValetCASelfSigned.key');

        if ($this->files->exists($caKeyPath) && $this->files->exists($caPemPath)) {

            $isTrusted = $this->cli->run(sprintf(
                'security verify-cert -c "%s"', $caPemPath
            ));

            if (! str_contains($isTrusted, '...certificate verification successful.')) {
                $this->trustCa($caPemPath);
            }

            return;
        }

        $oName = 'Laravel Valet CA Self Signed Organization';
        $cName = 'Laravel Valet CA Self Signed CN';

        if ($this->files->exists($caKeyPath)) {
            $this->files->unlink($caKeyPath);
        }
        if ($this->files->exists($caPemPath)) {
            $this->files->unlink($caPemPath);
        }

        $this->cli->run(sprintf(
            'sudo security delete-certificate -c "%s" /Library/Keychains/System.keychain',
            $cName
        ));

        $this->cli->runAsUser(sprintf(
            'openssl req -new -newkey rsa:2048 -days %s -nodes -x509 -subj "/C=/ST=/O=%s/localityName=/commonName=%s/organizationalUnitName=Developers/emailAddress=%s/" -keyout "%s" -out "%s" -addext "basicConstraints=critical,CA:TRUE" -addext "keyUsage=critical,digitalSignature,keyCertSign" -addext "subjectKeyIdentifier=hash"',
            $caExpireInDays, $oName, $cName, 'rootcertificate@laravel.valet', $caKeyPath, $caPemPath
        ));
        $this->trustCa($caPemPath);
    }

    /**
     * If CA and root certificates exist, remove them.
     */
    public function removeCa(): void
    {
        foreach (['pem', 'key', 'srl'] as $ending) {
            $path = $this->caPath('LaravelValetCASelfSigned.'.$ending);

            if ($this->files->exists($path)) {
                $this->files->unlink($path);
            }
        }

        $cName = 'Laravel Valet CA Self Signed CN';

        $this->cli->run(sprintf(
            'sudo security delete-certificate -c "%s" /Library/Keychains/System.keychain',
            $cName
        ));
    }

    /**
     * Create and trust a certificate for the given URL.
     *
     * @param  int  $caExpireInDays  The number of days the self signed certificate is valid.
     */
    public function createCertificate(string $url, int $caExpireInDays): void
    {
        $caPemPath = $this->caPath('LaravelValetCASelfSigned.pem');
        $caKeyPath = $this->caPath('LaravelValetCASelfSigned.key');
        $caSrlPath = $this->caPath('LaravelValetCASelfSigned.srl');
        $keyPath = $this->certificatesPath($url, 'key');
        $csrPath = $this->certificatesPath($url, 'csr');
        $crtPath = $this->certificatesPath($url, 'crt');
        $confPath = $this->certificatesPath($url, 'conf');

        $this->buildCertificateConf($confPath, $url);
        $this->createPrivateKey($keyPath);
        $this->createSigningRequest($url, $keyPath, $csrPath);

        $caSrlParam = '-CAserial '.escapeshellarg($caSrlPath);
        if (! $this->files->exists($caSrlPath)) {
            $caSrlParam .= ' -CAcreateserial';
        }

        $command = sprintf(
            'openssl x509 -req -sha256 -days %s -CA %s -CAkey %s %s -in %s -out %s -extensions v3_req -extfile %s',
            $caExpireInDays, escapeshellarg($caPemPath), escapeshellarg($caKeyPath), $caSrlParam,
            escapeshellarg($csrPath), escapeshellarg($crtPath), escapeshellarg($confPath)
        );

        $result = $this->cli->runAsUser($command);

        // If cert could not be created using runAsUser(), use run().
        if (str_contains($result, 'Permission denied')) {
            $this->cli->run($command);
        }
    }

    /**
     * Create the private key for the TLS certificate.
     */
    public function createPrivateKey(string $keyPath): void
    {
        $this->cli->runAsUser(sprintf('openssl genrsa -out %s 2048', escapeshellarg($keyPath)));
    }

    /**
     * Create the signing request for the TLS certificate.
     */
    public function createSigningRequest(string $url, string $keyPath, string $csrPath): void
    {
        $this->cli->runAsUser(sprintf(
            'openssl req -new -key %s -out %s -subj %s',
            escapeshellarg($keyPath), escapeshellarg($csrPath),
            escapeshellarg('/C=/ST=/O=/localityName=/commonName='.$url.'/organizationalUnitName=/emailAddress='.$url.'@laravel.valet/')
        ));
    }

    /**
     * Trust the given root certificate file in the macOS Keychain.
     */
    public function trustCa(string $caPemPath): void
    {
        info('Trusting Laravel Valet Certificate Authority...');
        $result = $this->cli->run(sprintf(
            'sudo security add-trusted-cert -d -r trustRoot -k /Library/Keychains/System.keychain "%s"',
            $caPemPath
        ));
        if ($result) {
            throw new DomainException('The Certificate Authority must be trusted. Please run the command again.');
        }
    }

    /**
     * Trust the given certificate file in the Mac Keychain.
     */
    public function trustCertificate(string $crtPath): void
    {
        $this->cli->run(sprintf(
            'sudo security add-trusted-cert -d -r trustAsRoot -k /Library/Keychains/System.keychain %s', escapeshellarg($crtPath)
        ));
    }

    /**
     * Build the SSL config for the given URL.
     */
    public function buildCertificateConf(string $path, string $url): void
    {
        $config = str_replace('VALET_DOMAIN', $url, $this->files->getStub('openssl.conf'));
        $this->files->putAsUser($path, $config);
    }

    /**
     * Build the TLS secured Nginx server for the given URL.
     */
    public function buildSecureNginxServer(string $url, ?string $siteConf = null): string
    {
        if ($siteConf === null) {
            $siteConf = $this->replaceOldLoopbackWithNew(
                $this->files->getStub('secure.valet.conf'),
                'VALET_LOOPBACK',
                $this->valetLoopback()
            );
        }

        return str_replace(
            ['VALET_HOME_PATH', 'VALET_SERVER_PATH', 'VALET_STATIC_PREFIX', 'VALET_SITE', 'VALET_CERT', 'VALET_KEY'],
            [
                $this->valetHomePath(),
                VALET_SERVER_PATH,
                VALET_STATIC_PREFIX,
                $url,
                $this->certificatesPath($url, 'crt'),
                $this->certificatesPath($url, 'key'),
            ],
            $siteConf
        );
    }

    /**
     * Create new nginx config or modify existing nginx config to isolate this site
     * to a custom version of PHP.
     */
    public function isolate(string $valetSite, string $phpVersion): void
    {
        if ($this->files->exists($this->nginxPath($valetSite))) {
            // Modify the existing config if it exists (likely because it's secured)
            $siteConf = $this->files->get($this->nginxPath($valetSite));
            $siteConf = $this->replaceSockFile($siteConf, $phpVersion);
        } else {
            $siteConf = str_replace(
                ['VALET_HOME_PATH', 'VALET_SERVER_PATH', 'VALET_STATIC_PREFIX', 'VALET_SITE', 'VALET_PHP_FPM_SOCKET', 'VALET_ISOLATED_PHP_VERSION'],
                [VALET_HOME_PATH, VALET_SERVER_PATH, VALET_STATIC_PREFIX, $valetSite, PhpFpm::fpmSockName($phpVersion), $phpVersion],
                $this->replaceLoopback($this->files->getStub('site.valet.conf'))
            );
        }

        $this->files->putAsUser($this->nginxPath($valetSite), $siteConf);
    }

    /**
     * Remove PHP Version isolation from a specific site.
     */
    public function removeIsolation(string $valetSite): void
    {
        // If a site has an SSL certificate, we need to keep its custom config file, but we can
        // just re-generate it without defining a custom `valet.sock` file
        if ($this->files->exists($this->certificatesPath($valetSite, 'crt'))) {
            $siteConf = $this->buildSecureNginxServer($valetSite);
            $this->files->putAsUser($this->nginxPath($valetSite), $siteConf);
        } else {
            // When site doesn't have SSL, we can remove the custom nginx config file to remove isolation
            $this->files->unlink($this->nginxPath($valetSite));
        }
    }

    /**
     * Unsecure the given URL so that it will use HTTP again.
     */
    public function unsecure(string $url): void
    {
        // Extract in order to later preserve custom PHP version config when unsecuring. Example output: "74"
        $phpVersion = $this->customPhpVersion($url);

        if ($this->files->exists($this->certificatesPath($url, 'crt'))) {
            $this->files->unlink($this->nginxPath($url));

            $this->files->unlink($this->certificatesPath($url, 'conf'));
            $this->files->unlink($this->certificatesPath($url, 'key'));
            $this->files->unlink($this->certificatesPath($url, 'csr'));
            $this->files->unlink($this->certificatesPath($url, 'crt'));
        }

        $this->cli->run(sprintf('sudo security delete-certificate -c %s /Library/Keychains/System.keychain', escapeshellarg($url)));
        $this->cli->run(sprintf('sudo security delete-certificate -c %s /Library/Keychains/System.keychain', escapeshellarg('*.'.$url)));
        $this->cli->run(sprintf(
            'sudo security find-certificate -e %s -a -Z | grep SHA-1 | sudo awk \'{system("security delete-certificate -Z \'$NF\' /Library/Keychains/System.keychain")}\'',
            escapeshellarg($url.'@laravel.valet')
        ));

        // If the user had isolated the PHP version for this site, swap out .sock file
        if ($phpVersion) {
            $this->isolate($url, $phpVersion);
        }
    }

    /**
     * Un-secure all sites.
     */
    public function unsecureAll(): void
    {
        $tld = $this->config->read()['tld'];

        $secured = $this->parked()
            ->merge($this->links())
            ->sort()
            ->where('secured', ' X');

        if ($secured->count() === 0) {
            info('No sites to unsecure. You may list all servable sites or links by running <comment>valet parked</comment> or <comment>valet links</comment>.');

            return;
        }

        info('Attempting to unsecure the following sites:');
        table(['Site', 'SSL', 'URL', 'Path'], $secured->toArray());

        foreach ($secured->pluck('site') as $url) {
            if (! $this->secureProxy($url.'.'.$tld, false)) {
                $this->unsecure($url.'.'.$tld);
            }
        }

        $remaining = $this->parked()
            ->merge($this->links())
            ->sort()
            ->where('secured', ' X');
        if ($remaining->count() > 0) {
            warning('We were not succesful in unsecuring the following sites:');
            table(['Site', 'SSL', 'URL', 'Path'], $remaining->toArray());
        }
        info('unsecure --all was successful.');
    }

    /**
     * Build the Nginx proxy config for the specified domain.
     *
     * @param  string  $url  The domain name to serve
     * @param  string  $host  The URL to proxy to, eg: http://127.0.0.1:8080
     */
    public function proxyCreate(string $url, string $host, bool $secure = false, int $certificateExpireInDays = 396): void
    {
        if (! preg_match('~^https?://.*$~', $host)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a valid URL', $host));
        }

        $tld = $this->config->read()['tld'];

        foreach (explode(',', $url) as $proxyUrl) {
            if (! ends_with($proxyUrl, '.'.$tld)) {
                $proxyUrl .= '.'.$tld;
            }

            $siteConf = $this->replaceOldLoopbackWithNew(
                $this->files->getStub($secure ? 'secure.proxy.valet.conf' : 'proxy.valet.conf'),
                'VALET_LOOPBACK',
                $this->valetLoopback()
            );

            $siteConf = str_replace(
                ['VALET_HOME_PATH', 'VALET_SERVER_PATH', 'VALET_STATIC_PREFIX', 'VALET_SITE', 'VALET_PROXY_HOST'],
                [$this->valetHomePath(), VALET_SERVER_PATH, VALET_STATIC_PREFIX, $proxyUrl, $host],
                $siteConf
            );

            if ($secure) {
                $this->secure($proxyUrl, $siteConf, $certificateExpireInDays);
            } else {
                $this->put($proxyUrl, $siteConf);
            }

            $protocol = $secure ? 'https' : 'http';

            info('Valet will now proxy ['.$protocol.'://'.$proxyUrl.'] traffic to ['.$host.'].');
        }
    }

    /**
     * Unsecure the given URL so that it will use HTTP again.
     */
    public function proxyDelete(string $url): void
    {
        $tld = $this->config->read()['tld'];

        $proxyUrls = collect(explode(',', $url))->map(
            fn (string $proxyUrl) => ends_with($proxyUrl, '.'.$tld) ? $proxyUrl : $proxyUrl.'.'.$tld
        );

        foreach ($proxyUrls as $proxyUrl) {
            $host = $this->getProxyHostForSite($proxyUrl);
            $process = $this->proxyProcesses()[$proxyUrl] ?? null;

            $this->unsecure($proxyUrl);
            $this->files->unlink($this->nginxPath($proxyUrl));
            $this->proxyProcessDelete($proxyUrl);

            info('Valet will no longer proxy [https://'.$proxyUrl.'].');

            // Any other domain still proxied to the same host is served by that command, so it moves there.
            $sibling = $process ? $this->proxies()->first(
                fn (array $proxy) => $proxy['path'] === $host && ! $proxyUrls->contains($proxy['site'].'.'.$tld)
            ) : null;

            if ($sibling) {
                info('['.$sibling['site'].'.'.$tld.'] also proxies to ['.$host.'], so Valet moves the command it kept running for ['.$proxyUrl.'] there.');

                $this->proxyProcessCreate($sibling['site'], $process['command'], $process['directory']);
            } elseif ($process) {
                info('Valet stopped the command it kept running for ['.$proxyUrl.'].');
            }
        }
    }

    /**
     * Secure or unsecure the given URL as the proxy it is, so it keeps proxying. Returns false
     * if the URL isn't a proxy created by Valet.
     */
    public function secureProxy(string $url, bool $secure, int $certificateExpireInDays = 396): bool
    {
        $siteConf = $this->getSiteConfigFileContents($url);

        if (! $siteConf
            || ! preg_match('/^# valet stub: (secure\.)?proxy\.valet\.conf/', $siteConf)
            || ! $host = $this->getProxyHostForSite($url, $siteConf)) {
            return false;
        }

        $this->proxyCreate($url, $host, $secure, $certificateExpireInDays);

        return true;
    }

    /**
     * Keep the given command running with a launchd agent, so the proxied server is always up.
     *
     * The agent starts at login and restarts the command if it exits. Each time the command starts,
     * its log is emptied if it has reached 10 MB. It is keyed on the first domain of the proxy and runs with the
     * PATH of the shell that created it, or that last ran "valet start" or "valet restart".
     */
    public function proxyProcessCreate(string $url, string $command, string $directory): void
    {
        $tld = $this->config->read()['tld'];
        $proxyUrl = explode(',', $url)[0];

        if (! ends_with($proxyUrl, '.'.$tld)) {
            $proxyUrl .= '.'.$tld;
        }

        $label = 'com.laravel.valet.proxy.'.$proxyUrl;
        $plistPath = $this->launchAgentsPath($label.'.plist');
        $replacing = $this->files->exists($plistPath);

        $this->proxyProcessDelete($proxyUrl);

        $logPath = $this->valetHomePath().'/Log/'.$proxyUrl.'-process.log';
        $domain = $this->launchdUserDomain();

        $this->files->ensureDirExists($this->launchAgentsPath(), user());

        $this->files->putAsUser($plistPath, str_replace(
            ['VALET_PROXY_LABEL', 'VALET_PROXY_DIRECTORY', 'VALET_PROXY_COMMAND', 'VALET_PROXY_PATH', 'VALET_PROXY_LOG'],
            array_map(fn (string $value) => htmlspecialchars($value, ENT_XML1 | ENT_SUBSTITUTE), [
                $label,
                $directory,
                $command,
                (string) getenv('PATH'),
                $logPath,
            ]),
            $this->files->getStub('proxy.plist')
        ));

        $started = true;

        // "valet stop" disables the agent, so it is enabled again before it is loaded.
        $this->cli->run('launchctl enable '.escapeshellarg($domain.'/'.$label));
        $this->cli->run(
            'launchctl bootstrap '.$domain.' '.escapeshellarg($plistPath),
            function ($exitCode, $outputMessage) use ($command, $plistPath, $replacing, &$started) {
                $started = false;
                $error = "Valet could not start [$command] [$exitCode: ".trim($outputMessage).'].';

                // The agent is the only record of a command that already existed, so it is kept for a retry.
                if ($replacing) {
                    return warning($error.' Run "valet start" to try again.');
                }

                $this->files->unlink($plistPath);

                warning($error);
            }
        );

        if ($started) {
            info('Valet will keep ['.$command.'] running in ['.$directory.'] for ['.$proxyUrl.'], with its output in ['.$logPath.'].');
        }
    }

    /**
     * Stop the command kept running for the given proxy URL, if there is one.
     */
    public function proxyProcessDelete(string $proxyUrl): void
    {
        $plistPath = $this->launchAgentsPath('com.laravel.valet.proxy.'.$proxyUrl.'.plist');

        if (! $this->files->exists($plistPath)) {
            return;
        }

        $domain = $this->launchdUserDomain();

        $this->cli->run('launchctl bootout '.$domain.' '.escapeshellarg($plistPath));
        // Clears the override "valet stop" leaves, which launchd keeps after the agent is gone.
        $this->cli->run('launchctl enable '.escapeshellarg($domain.'/com.laravel.valet.proxy.'.$proxyUrl));
        $this->files->unlink($plistPath);
    }

    /**
     * Determine if a command is kept running for the given proxy.
     */
    public function hasProxyProcess(string $name): bool
    {
        return $this->files->exists($this->launchAgentsPath('com.laravel.valet.proxy.'.$this->domain($name).'.plist'));
    }

    /**
     * Get the proxy whose command is kept running for the given name or, without a name, for the
     * Laravel Rust or Go application in the given directory, also when it was linked under another name.
     */
    public function proxyProcessFor(?string $name, string $directory): ?string
    {
        if ($name) {
            return $this->hasProxyProcess($name) ? $name : null;
        }

        if (! $this->isLaravelRustOrGoApp($directory)) {
            return null;
        }

        return collect($this->proxyProcesses())->search(fn (array $process) => $process['directory'] === $directory) ?: null;
    }

    /**
     * Get the commands kept running for proxies, keyed by the first domain of their proxy.
     *
     * @return array<string, array{command: string, directory: string}>
     */
    public function proxyProcesses(): array
    {
        if (! $this->files->isDir($this->launchAgentsPath())) {
            return [];
        }

        $processes = [];

        foreach ($this->files->scandir($this->launchAgentsPath()) as $file) {
            if (preg_match('/^com\.laravel\.valet\.proxy\.(.+)\.plist$/', $file, $matches)) {
                $plist = $this->files->get($this->launchAgentsPath($file));

                preg_match('#<key>WorkingDirectory</key>\s*<string>([^<]*)</string>#', $plist, $directory);
                preg_match('#<string>([^<]*)</string>\s*</array>#', $plist, $command);

                $processes[$matches[1]] = [
                    'command' => html_entity_decode($command[1] ?? '', ENT_XML1),
                    'directory' => html_entity_decode($directory[1] ?? '', ENT_XML1),
                ];
            }
        }

        return $processes;
    }

    /**
     * Determine if the given directory holds a Laravel Rust or Laravel Go application.
     *
     * The Laravel CLI tries Rust and Go before PHP. Valet tries PHP first: a directory with an
     * artisan file stays a PHP site, so a Rust crate or Go module inside a PHP application
     * doesn't change how it is served.
     */
    public function isLaravelRustOrGoApp(string $path): bool
    {
        if ($this->files->exists($path.'/artisan')) {
            return false;
        }

        return ($this->files->exists($path.'/Cargo.toml')
                && $this->isLaravelRustManifest($this->files->get($path.'/Cargo.toml')))
            || ($this->files->exists($path.'/go.mod')
                && preg_match('/^\s*(require\s+)?go\.laravel\.com\s/m', $this->files->get($path.'/go.mod')) === 1);
    }

    /**
     * Serve the Laravel Rust or Laravel Go application in the given directory: proxy its domain to a
     * port of its own and keep "laravel dev" running there, which rebuilds the server when code changes.
     *
     * A link made for the application before Valet served these would hide its proxy, so it is removed.
     */
    public function linkLaravelRustOrGo(string $path, string $name, bool $secure): void
    {
        if ($this->files->isLink($this->sitesPath($name))) {
            $this->files->unlink($this->sitesPath($name));
        }

        $port = $this->proxyPort($name);
        $url = ($secure ? 'https' : 'http').'://'.$this->domain($name);

        $this->proxyCreate($name, 'http://127.0.0.1:'.$port, $secure);
        $this->proxyProcessCreate($name, 'SERVER_PORT='.$port.' APP_URL='.escapeshellarg($url).' laravel dev', $path);
    }

    /**
     * Determine if the given Cargo.toml is a Laravel Rust application's. Like the Laravel CLI, it
     * needs a library named "app" and a laravel-rust entry in [dependencies], as a key under
     * [dependencies], a dotted key or a [dependencies.laravel-rust] table. It reads the manifest
     * line by line, so inline tables such as lib = { name = "app" } are not recognised.
     */
    private function isLaravelRustManifest(string $manifest): bool
    {
        $table = '';
        $libraryIsApp = $dependsOnLaravelRust = false;

        foreach (preg_split('/\R/', $manifest) as $line) {
            if (preg_match('/^\s*\[\[?([^\[\]]+)\]\]?\s*(#.*)?$/', $line, $matches)) {
                $key = $table = preg_replace('/[\s"\']/', '', $matches[1]);
            } elseif (preg_match('/^\s*([\w.\-"\' ]+?)\s*=\s*(.*)$/', $line, $matches)) {
                $key = ltrim($table.'.'.preg_replace('/[\s"\']/', '', $matches[1]), '.');
                $libraryIsApp = $libraryIsApp || ($key === 'lib.name' && preg_match('/^["\']app["\']\s*(#.*)?$/', $matches[2]) === 1);
            } else {
                continue;
            }

            $dependsOnLaravelRust = $dependsOnLaravelRust
                || $key === 'dependencies.laravel-rust'
                || str_starts_with($key, 'dependencies.laravel-rust.');
        }

        return $libraryIsApp && $dependsOnLaravelRust;
    }

    /**
     * Get the port the given proxy already uses, or else the first port from 8100
     * that no other proxy uses and nothing is listening on.
     */
    public function proxyPort(string $name): int
    {
        $ports = $this->proxies()->map(fn (array $proxy) => parse_url($proxy['path'], PHP_URL_PORT));

        if ($ports->get($name)) {
            return $ports->get($name);
        }

        $port = 8100;

        while ($ports->contains($port) || $this->isPortInUse($port)) {
            $port++;
        }

        return $port;
    }

    /**
     * Determine if something is listening on the given local port.
     */
    public function isPortInUse(int $port): bool
    {
        $connection = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.2);

        if ($connection === false) {
            return false;
        }

        fclose($connection);

        return true;
    }

    /**
     * Stop every command kept running for a proxy until "valet start" or "valet restart", also
     * across a restart of the Mac.
     */
    public function stopProxyProcesses(): void
    {
        foreach (array_keys($this->proxyProcesses()) as $proxyUrl) {
            $label = 'com.laravel.valet.proxy.'.$proxyUrl;
            $domain = $this->launchdUserDomain();

            $this->cli->run('launchctl bootout '.$domain.' '.escapeshellarg($this->launchAgentsPath($label.'.plist')));
            $this->cli->run('launchctl disable '.escapeshellarg($domain.'/'.$label));

            info('Valet stopped the command it kept running for ['.$proxyUrl.'].');
        }
    }

    /**
     * Start every command kept running for a proxy again, with the PATH of the current shell.
     */
    public function startProxyProcesses(): void
    {
        foreach ($this->proxyProcesses() as $proxyUrl => $process) {
            $this->proxyProcessCreate($proxyUrl, $process['command'], $process['directory']);
        }
    }

    /**
     * Stop every command kept running for a proxy, for uninstall purpose.
     */
    public function uninstallProxyProcesses(): void
    {
        foreach (array_keys($this->proxyProcesses()) as $proxyUrl) {
            $this->proxyProcessDelete($proxyUrl);
        }
    }

    /**
     * Get the launchd domain of the user's login session, which runs their launch agents.
     */
    public function launchdUserDomain(): string
    {
        return 'gui/'.trim($this->cli->run('id -u '.escapeshellarg(user())));
    }

    /**
     * Get the path to the user's launch agents.
     */
    public function launchAgentsPath(?string $additionalPath = null): string
    {
        $path = testing() ? VALET_HOME_PATH.'/LaunchAgents' : $_SERVER['HOME'].'/Library/LaunchAgents';

        return $path.($additionalPath ? '/'.$additionalPath : '');
    }

    /**
     * Create the given nginx host.
     */
    public function put(string $url, string $siteConf): void
    {
        $this->unsecure($url);

        $this->files->ensureDirExists($this->nginxPath(), user());

        $this->files->putAsUser(
            $this->nginxPath($url), $siteConf
        );
    }

    /**
     * Remove old loopback interface alias and add a new one if necessary.
     */
    public function aliasLoopback(string $oldLoopback, string $loopback): void
    {
        if ($oldLoopback !== VALET_LOOPBACK) {
            $this->removeLoopbackAlias($oldLoopback);
        }

        if ($loopback !== VALET_LOOPBACK) {
            $this->addLoopbackAlias($loopback);
        }

        $this->updateLoopbackPlist($loopback);
    }

    /**
     * Remove loopback interface alias.
     */
    public function removeLoopbackAlias(string $loopback): void
    {
        $this->cli->run(sprintf(
            'sudo ifconfig lo0 -alias %s', $loopback
        ));

        info('['.$loopback.'] loopback interface alias removed.');
    }

    /**
     * Add loopback interface alias.
     */
    public function addLoopbackAlias(string $loopback): void
    {
        $this->cli->run(sprintf(
            'sudo ifconfig lo0 alias %s', $loopback
        ));

        info('['.$loopback.'] loopback interface alias added.');
    }

    /**
     * Remove old LaunchDaemon and create a new one if necessary.
     */
    public function updateLoopbackPlist(string $loopback): void
    {
        $this->removeLoopbackPlist();

        if ($loopback !== VALET_LOOPBACK) {
            $this->files->put(
                $this->plistPath(),
                str_replace(
                    'VALET_LOOPBACK',
                    $loopback,
                    $this->files->getStub('loopback.plist')
                )
            );

            info('['.$this->plistPath().'] persistent loopback interface alias launch daemon added.');
        }
    }

    /**
     * Remove loopback interface alias launch daemon plist file.
     */
    public function removeLoopbackPlist(): void
    {
        if ($this->files->exists($this->plistPath())) {
            $this->files->unlink($this->plistPath());

            info('['.$this->plistPath().'] persistent loopback interface alias launch daemon removed.');
        }
    }

    /**
     * Remove loopback interface alias and launch daemon plist file for uninstall purpose.
     */
    public function uninstallLoopback(): void
    {
        if (($loopback = $this->valetLoopback()) !== VALET_LOOPBACK) {
            $this->removeLoopbackAlias($loopback);
        }

        $this->removeLoopbackPlist();
    }

    /**
     * Return Valet home path constant.
     */
    public function valetHomePath(): string
    {
        return VALET_HOME_PATH;
    }

    /**
     * Return Valet loopback configuration.
     */
    public function valetLoopback(): string
    {
        return $this->config->read()['loopback'];
    }

    /**
     * Get the path to loopback LaunchDaemon.
     */
    public function plistPath(): string
    {
        return '/Library/LaunchDaemons/com.laravel.valet.loopback.plist';
    }

    /**
     * Get the path to Nginx site configuration files.
     */
    public function nginxPath(?string $additionalPath = null): string
    {
        return $this->valetHomePath().'/Nginx'.($additionalPath ? '/'.$additionalPath : '');
    }

    /**
     * Get the path to the linked Valet sites.
     */
    public function sitesPath(?string $link = null): string
    {
        return $this->valetHomePath().'/Sites'.($link ? '/'.$link : '');
    }

    /**
     * Get the path to the Valet CA certificates.
     */
    public function caPath(?string $caFile = null): string
    {
        return $this->valetHomePath().'/CA'.($caFile ? '/'.$caFile : '');
    }

    /**
     * Get the path to the Valet TLS certificates.
     */
    public function certificatesPath(?string $url = null, ?string $extension = null): string
    {
        $url = $url ? '/'.$url : '';
        $extension = $extension ? '.'.$extension : '';

        return $this->valetHomePath().'/Certificates'.$url.$extension;
    }

    /**
     * Make the domain name based on parked domains or the internal TLD.
     */
    public function domain(?string $domain): string
    {
        // if ($this->parked()->pluck('site')->contains($domain)) {
        //     return $domain;
        // }

        // if ($parked = $this->parked()->where('path', getcwd())->first()) {
        //     return $parked['site'];
        // }

        // Don't add .TLD if user already passed the string in with the TLD on the end
        if ($domain && str_contains($domain, '.'.$this->config->read()['tld'])) {
            return $domain;
        }

        // Return either the passed domain, or the current folder name, with .TLD appended
        return ($domain ?: $this->host(getcwd())).'.'.$this->config->read()['tld'];
    }

    /**
     * Replace Loopback configuration line in Valet site configuration file contents.
     */
    public function replaceLoopback(string $siteConf): string
    {
        $loopback = $this->config->read()['loopback'];

        if ($loopback === VALET_LOOPBACK) {
            return $siteConf;
        }

        $str = '#listen VALET_LOOPBACK:80; # valet loopback';

        return str_replace(
            $str,
            substr(str_replace('VALET_LOOPBACK', $loopback, $str), 1),
            $siteConf
        );
    }

    /**
     * Extract PHP version of exising nginx conifg.
     */
    public function customPhpVersion(string $url): ?string
    {
        if ($this->files->exists($this->nginxPath($url))) {
            $siteConf = $this->files->get($this->nginxPath($url));

            if (starts_with($siteConf, '# '.ISOLATED_PHP_VERSION)) {
                $firstLine = explode(PHP_EOL, $siteConf)[0];

                return preg_replace("/[^\d]*/", '', $firstLine); // Example output: "74" or "81"
            }
        }

        return null;
    }

    /**
     * Replace .sock file in an Nginx site configuration file contents.
     */
    public function replaceSockFile(string $siteConf, string $phpVersion): string
    {
        $sockFile = PhpFpm::fpmSockName($phpVersion);

        $siteConf = preg_replace('/valet[0-9]*.sock/', $sockFile, $siteConf);
        $siteConf = preg_replace('/# '.ISOLATED_PHP_VERSION.'.*\n/', '', $siteConf); // Remove ISOLATED_PHP_VERSION line from config

        return '# '.ISOLATED_PHP_VERSION.'='.$phpVersion.PHP_EOL.$siteConf;
    }

    /**
     * Get configuration items defined in .valetrc for a site.
     */
    public function valetRc(string $siteName, ?string $cwd = null): array
    {
        if ($cwd) {
            $path = $cwd.'/.valetrc';
        } elseif ($path = $this->getSitePath($siteName)) {
            $path = $path.'/.valetrc';
        } else {
            return [];
        }

        if ($this->files->exists($path)) {
            return collect(explode(PHP_EOL, trim($this->files->get($path))))->filter(function ($line) {
                return str_contains($line, '=');
            })->mapWithKeys(function ($item, $index) {
                [$key, $value] = explode('=', $item);

                return [strtolower($key) => $value];
            })->all();
        }

        return [];
    }

    /**
     * Get PHP version from .valetrc or .valetphprc for a site.
     */
    public function phpRcVersion(string $siteName, ?string $cwd = null): ?string
    {
        if ($cwd) {
            $oldPath = $cwd.'/.valetphprc';
        } elseif ($path = $this->getSitePath($siteName)) {
            $oldPath = $path.'/.valetphprc';
        } else {
            return null;
        }

        if ($this->files->exists($oldPath)) {
            return PhpFpm::normalizePhpVersion(trim($this->files->get($oldPath)));
        }

        $valetRc = $this->valetRc($siteName, $cwd);

        return PhpFpm::normalizePhpVersion(data_get($valetRc, 'php'));
    }

    /**
     * Get PHP version from composer.json for a site.
     */
    public function phpComposerVersion(string $siteName, ?string $cwd = null): ?string
    {
        if ($cwd) {
            $path = $cwd.'/composer.json';
        } elseif ($path = $this->getSitePath($siteName)) {
            $path = $path.'/composer.json';
        } else {
            return null;
        }

        if (! $this->files->exists($path)) {
            return null;
        }

        $composer = json_decode($this->files->get($path), true);
        $constraint = data_get($composer, 'require.php', data_get($composer, 'require.php-64bit', data_get($composer, 'config.platform.php')));
        if (empty($constraint)) {
            return null;
        }

        try {
            $linkedVersion = $this->brew->linkedPhp();
            if (Semver::satisfies(substr($linkedVersion, 4), $constraint)) {
                return $linkedVersion;
            }
        } catch (UnexpectedValueException|DomainException $e) {
            return null;
        }

        // Find the lowest supported PHP version that satisfies the constraint (We do not suddenly want to raise the php version if a new one comes out)
        $phpVersion = $this->brew->supportedPhpVersions()->reverse()->first(function ($formula) use ($constraint) {
            if ($formula === 'php') {
                return false;
            }

            $version = substr($formula, 4);

            return Semver::satisfies($version, $constraint);
        });

        return $phpVersion ? PhpFpm::normalizePhpVersion($phpVersion) : null;
    }
}
