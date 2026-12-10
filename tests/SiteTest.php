<?php

use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Valet\Brew;
use Valet\CommandLine;
use Valet\Configuration;
use Valet\Filesystem;
use Valet\Site;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

use function Valet\resolve;
use function Valet\swap;
use function Valet\user;

class SiteTest extends TestCase
{
    use UsesNullWriter;

    public function set_up()
    {
        $_SERVER['SUDO_USER'] = user();

        Container::setInstance(new Container);
        $this->setNullWriter();
    }

    public function tear_down()
    {
        exec('rm -rf '.__DIR__.'/output');
        mkdir(__DIR__.'/output');
        touch(__DIR__.'/output/.gitkeep');

        Mockery::close();
    }

    public function test_get_certificates_will_return_with_multi_segment_tld()
    {
        $files = Mockery::mock(Filesystem::class);
        $files->shouldReceive('scandir')
            ->once()
            ->with($certPath = '/Users/testuser/.config/valet/Certificates')
            ->andReturn(['helloworld.multi.segment.tld.com.crt']);
        $files->shouldReceive('ensureDirExists')
            ->once()
            ->with('/Users/testuser/.config/valet/Certificates', user());
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->once()
            ->andReturn(['tld' => 'multi.segment.tld.com']);

        swap(Filesystem::class, $files);
        swap(Configuration::class, $config);

        /** @var Site $site */
        $site = resolve(Site::class);
        $certs = $site->getCertificates($certPath);
        $this->assertSame(['helloworld' => 0], $certs->all());
    }

    public function test_get_sites_will_return_if_secured()
    {
        $files = Mockery::mock(Filesystem::class);
        $dirPath = '/Users/usertest/parkedpath';
        $files->shouldReceive('scandir')
            ->once()
            ->with($dirPath)
            ->andReturn(['sitetwo', 'sitethree']);
        $files->shouldReceive('isLink')
            ->andReturn(false);
        $files->shouldReceive('realpath')
            ->twice()
            ->andReturn($dirPath.'/sitetwo', $dirPath.'/sitethree');
        $files->shouldReceive('isDir')->andReturn(true);
        $files->shouldReceive('ensureDirExists')
            ->once()
            ->with($dirPath, user());
        $files->shouldReceive('exists')->andReturn(false);

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->once()
            ->andReturn(['tld' => 'local']);

        $brew = Mockery::mock(Brew::class);
        $brew->shouldReceive('linkedPhp')->andReturn('php@8.1');

        swap(Filesystem::class, $files);
        swap(Configuration::class, $config);
        swap(Brew::class, $brew);

        /** @var Site $site */
        $site = resolve(Site::class);

        $phpVersion = $site->brew->linkedPhp();

        $certs = Mockery::mock(Collection::class);
        $certs->shouldReceive('has')
            ->twice()
            ->with(Mockery::on(function ($arg) {
                return $arg === 'sitetwo' || $arg === 'sitethree';
            }))
            ->andReturn(false, true);

        $sites = $site->getSites($dirPath, $certs);

        $this->assertCount(2, $sites);
        $this->assertSame([
            'site' => 'sitetwo',
            'secured' => '',
            'url' => 'http://sitetwo.local',
            'path' => $dirPath.'/sitetwo',
            'phpVersion' => $phpVersion,
        ], $sites->first());
        $this->assertSame([
            'site' => 'sitethree',
            'secured' => ' X',
            'url' => 'https://sitethree.local',
            'path' => $dirPath.'/sitethree',
            'phpVersion' => $phpVersion,
        ], $sites->last());
    }

    public function test_get_sites_will_work_with_non_symlinked_path()
    {
        $files = Mockery::mock(Filesystem::class);
        $dirPath = '/Users/usertest/parkedpath';
        $files->shouldReceive('scandir')
            ->once()
            ->with($dirPath)
            ->andReturn(['sitetwo']);
        $files->shouldReceive('isLink')
            ->once()
            ->with($dirPath.'/sitetwo')
            ->andReturn(false);
        $files->shouldReceive('realpath')
            ->once()
            ->with($dirPath.'/sitetwo')
            ->andReturn($dirPath.'/sitetwo');
        $files->shouldReceive('isDir')->once()->with($dirPath.'/sitetwo')->andReturn(true);
        $files->shouldReceive('ensureDirExists')
            ->once()
            ->with($dirPath, user());
        $files->shouldReceive('exists')->andReturn(false);

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->once()
            ->andReturn(['tld' => 'local']);

        $brew = Mockery::mock(Brew::class);
        $brew->shouldReceive('linkedPhp')->andReturn('php@8.1');

        swap(Filesystem::class, $files);
        swap(Configuration::class, $config);
        swap(Brew::class, $brew);

        /** @var Site $site */
        $site = resolve(Site::class);

        $phpVersion = $site->brew->linkedPhp();

        $sites = $site->getSites($dirPath, collect());
        $this->assertCount(1, $sites);
        $this->assertSame([
            'site' => 'sitetwo',
            'secured' => '',
            'url' => 'http://sitetwo.local',
            'path' => $dirPath.'/sitetwo',
            'phpVersion' => $phpVersion,
        ], $sites->first());
    }

    public function test_get_sites_will_not_return_if_path_is_not_directory()
    {
        $files = Mockery::mock(Filesystem::class);
        $dirPath = '/Users/usertest/parkedpath';
        $files->shouldReceive('scandir')
            ->once()
            ->with($dirPath)
            ->andReturn(['sitetwo', 'siteone']);
        $files->shouldReceive('isLink')->andReturn(false);
        $files->shouldReceive('realpath')->andReturn($dirPath.'/sitetwo', $dirPath.'/siteone');
        $files->shouldReceive('isDir')->twice()
            ->andReturn(false, true);
        $files->shouldReceive('ensureDirExists')
            ->once()
            ->with($dirPath, user());
        $files->shouldReceive('exists')->andReturn(false);

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->once()
            ->andReturn(['tld' => 'local']);

        $brew = Mockery::mock(Brew::class);
        $brew->shouldReceive('linkedPhp')->andReturn('php@8.1');

        swap(Filesystem::class, $files);
        swap(Configuration::class, $config);
        swap(Brew::class, $brew);

        /** @var Site $site */
        $site = resolve(Site::class);

        $phpVersion = $site->brew->linkedPhp();

        $sites = $site->getSites($dirPath, collect());
        $this->assertCount(1, $sites);
        $this->assertSame([
            'site' => 'siteone',
            'secured' => '',
            'url' => 'http://siteone.local',
            'path' => $dirPath.'/siteone',
            'phpVersion' => $phpVersion,
        ], $sites->first());
    }

    public function test_get_sites_will_work_with_symlinked_path()
    {
        $files = Mockery::mock(Filesystem::class);
        $dirPath = '/Users/usertest/apath';
        $files->shouldReceive('scandir')
            ->once()
            ->with($dirPath)
            ->andReturn(['siteone']);
        $files->shouldReceive('isLink')
            ->once()
            ->with($dirPath.'/siteone')
            ->andReturn(true);
        $files->shouldReceive('readLink')
            ->once()
            ->with($dirPath.'/siteone')
            ->andReturn($linkedPath = '/Users/usertest/linkedpath/siteone');
        $files->shouldReceive('isDir')->andReturn(true);
        $files->shouldReceive('ensureDirExists')
            ->once()
            ->with($dirPath, user());
        $files->shouldReceive('exists')->andReturn(false);

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->once()
            ->andReturn(['tld' => 'local']);

        $brew = Mockery::mock(Brew::class);
        $brew->shouldReceive('linkedPhp')->andReturn('php@8.1');

        swap(Filesystem::class, $files);
        swap(Configuration::class, $config);
        swap(Brew::class, $brew);

        /** @var Site $site */
        $site = resolve(Site::class);

        $phpVersion = $site->brew->linkedPhp();

        $sites = $site->getSites($dirPath, collect());
        $this->assertCount(1, $sites);
        $this->assertSame([
            'site' => 'siteone',
            'secured' => '',
            'url' => 'http://siteone.local',
            'path' => $linkedPath,
            'phpVersion' => $phpVersion,
        ], $sites->first());
    }

    public function test_symlink_creates_symlink_to_given_path()
    {
        $files = Mockery::mock(Filesystem::class);
        $files->shouldReceive('ensureDirExists')->once()->with(VALET_HOME_PATH.'/Sites', user());
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('prependPath')->once()->with(VALET_HOME_PATH.'/Sites');
        $files->shouldReceive('symlinkAsUser')->once()->with('target', VALET_HOME_PATH.'/Sites/link');

        swap(Filesystem::class, $files);
        swap(Configuration::class, $config);

        $linkPath = resolve(Site::class)->link('target', 'link');
        $this->assertSame(VALET_HOME_PATH.'/Sites/link', $linkPath);
    }

    public function test_unlink_removes_existing_symlink()
    {
        file_put_contents(__DIR__.'/output/file.out', 'test');
        symlink(__DIR__.'/output/file.out', __DIR__.'/output/link');
        $site = resolve(StubForRemovingLinks::class);
        $site->unlink('link');
        $this->assertFileDoesNotExist(__DIR__.'/output/link');

        $site = resolve(StubForRemovingLinks::class);
        $site->unlink('link');
        $this->assertFileDoesNotExist(__DIR__.'/output/link');
    }

    public function test_prune_links_removes_broken_symlinks_in_sites_path()
    {
        file_put_contents(__DIR__.'/output/file.out', 'test');
        symlink(__DIR__.'/output/file.out', __DIR__.'/output/link');
        unlink(__DIR__.'/output/file.out');
        $site = resolve(StubForRemovingLinks::class);
        $site->pruneLinks();
        $this->assertFileDoesNotExist(__DIR__.'/output/link');
    }

    public function test_certificates_trim_tld_for_custom_tlds()
    {
        $files = Mockery::mock(Filesystem::class);
        $files->shouldReceive('ensureDirExists')
            ->once()
            ->with('fake-cert-path', user());
        $files->shouldReceive('scandir')->once()->andReturn([
            'threeletters.dev.crt',
            'fiveletters.local.crt',
        ]);

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->once()
            ->andReturn(['tld' => 'other']);

        swap(Configuration::class, $config);
        swap(Filesystem::class, $files);

        $site = resolve(Site::class);
        $certs = $site->getCertificates('fake-cert-path')->flip();

        $this->assertEquals('threeletters', $certs->first());
        $this->assertEquals('fiveletters', $certs->last());
    }

    public function test_no_proxies()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test']);

        swap(Configuration::class, $config);

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $this->assertEquals([], $site->proxies()->all());
    }

    public function test_lists_proxies()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test']);

        swap(Configuration::class, $config);

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useFixture('Proxies');

        $this->assertEquals([
            'some-proxy.com' => [
                'site' => 'some-proxy.com',
                'secured' => ' X',
                'url' => 'https://some-proxy.com.test',
                'path' => 'https://127.0.0.1:8443',
            ],
            'some-other-proxy.com' => [
                'site' => 'some-other-proxy.com',
                'secured' => '',
                'url' => 'http://some-other-proxy.com.test',
                'path' => 'https://127.0.0.1:8443',
            ],
        ], $site->proxies()->all());
    }

    public function test_add_proxy()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        swap(Configuration::class, $config);

        swap(CommandLine::class, resolve(CommandLineFake::class));

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->assertCertificateNotExists('my-new-proxy.com.test');
        $site->assertNginxNotExists('my-new-proxy.com.test');

        $site->proxyCreate('my-new-proxy.com', 'https://127.0.0.1:9443', true);

        $site->assertCertificateExistsWithCounterValue('my-new-proxy.com.test', 0);
        $site->assertNginxExists('my-new-proxy.com.test');

        $this->assertEquals([
            'my-new-proxy.com' => [
                'site' => 'my-new-proxy.com',
                'secured' => ' X',
                'url' => 'https://my-new-proxy.com.test',
                'path' => 'https://127.0.0.1:9443',
            ],
        ], $site->proxies()->all());
    }

    public function test_add_multiple_proxies()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        swap(Configuration::class, $config);

        swap(CommandLine::class, resolve(CommandLineFake::class));

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->assertCertificateNotExists('my-new-proxy.com.test');
        $site->assertCertificateNotExists('my-other-new-proxy.com.test');
        $site->assertNginxNotExists('my-new-proxy.com.test');
        $site->assertNginxNotExists('my-other-new-proxy.com.test');

        $site->proxyCreate('my-new-proxy.com,my-other-new-proxy.com', 'https://127.0.0.1:9443', true);

        $site->assertCertificateExistsWithCounterValue('my-new-proxy.com.test', 0);
        $site->assertCertificateExistsWithCounterValue('my-other-new-proxy.com.test', 1);
        $site->assertNginxExists('my-new-proxy.com.test');
        $site->assertNginxExists('my-other-new-proxy.com.test');

        $this->assertEquals([
            'my-new-proxy.com' => [
                'site' => 'my-new-proxy.com',
                'secured' => ' X',
                'url' => 'https://my-new-proxy.com.test',
                'path' => 'https://127.0.0.1:9443',
            ],
            'my-other-new-proxy.com' => [
                'site' => 'my-other-new-proxy.com',
                'secured' => ' X',
                'url' => 'https://my-other-new-proxy.com.test',
                'path' => 'https://127.0.0.1:9443',
            ],
        ], $site->proxies()->all());
    }

    public function test_add_non_secure_proxy()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        swap(Configuration::class, $config);

        swap(CommandLine::class, resolve(CommandLineFake::class));

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->assertCertificateNotExists('my-new-proxy.com.test');
        $site->assertNginxNotExists('my-new-proxy.com.test');

        $site->proxyCreate('my-new-proxy.com', 'http://127.0.0.1:9443', false);

        $site->assertCertificateNotExists('my-new-proxy.com.test');
        $site->assertNginxExists('my-new-proxy.com.test');

        $this->assertEquals([
            'my-new-proxy.com' => [
                'site' => 'my-new-proxy.com',
                'secured' => '',
                'url' => 'http://my-new-proxy.com.test',
                'path' => 'http://127.0.0.1:9443',
            ],
        ], $site->proxies()->all());
    }

    public function test_add_multiple_non_secure_proxies()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        swap(Configuration::class, $config);

        swap(CommandLine::class, resolve(CommandLineFake::class));

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->assertCertificateNotExists('my-new-proxy.com.test');
        $site->assertCertificateNotExists('my-other-new-proxy.com.test');
        $site->assertNginxNotExists('my-new-proxy.com.test');
        $site->assertNginxNotExists('my-other-new-proxy.com.test');

        $site->proxyCreate('my-new-proxy.com,my-other-new-proxy.com', 'http://127.0.0.1:9443', false);

        $site->assertCertificateNotExists('my-new-proxy.com.test');
        $site->assertCertificateNotExists('my-other-new-proxy.com.test');
        $site->assertNginxExists('my-new-proxy.com.test');
        $site->assertNginxExists('my-other-new-proxy.com.test');

        $this->assertEquals([
            'my-new-proxy.com' => [
                'site' => 'my-new-proxy.com',
                'secured' => '',
                'url' => 'http://my-new-proxy.com.test',
                'path' => 'http://127.0.0.1:9443',
            ],
            'my-other-new-proxy.com' => [
                'site' => 'my-other-new-proxy.com',
                'secured' => '',
                'url' => 'http://my-other-new-proxy.com.test',
                'path' => 'http://127.0.0.1:9443',
            ],
        ], $site->proxies()->all());
    }

    public function test_add_proxy_clears_previous_proxy_certificate()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        swap(Configuration::class, $config);

        swap(CommandLine::class, resolve(CommandLineFake::class));

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->proxyCreate('my-new-proxy.com', 'https://127.0.0.1:7443', true);

        $site->assertCertificateExistsWithCounterValue('my-new-proxy.com.test', 0);

        $this->assertEquals([
            'my-new-proxy.com' => [
                'site' => 'my-new-proxy.com',
                'secured' => ' X',
                'url' => 'https://my-new-proxy.com.test',
                'path' => 'https://127.0.0.1:7443',
            ],
        ], $site->proxies()->all());

        // Note: different proxy port
        $site->proxyCreate('my-new-proxy.com', 'https://127.0.0.1:9443', true);

        // This shows we created a new certificate.
        $site->assertCertificateExistsWithCounterValue('my-new-proxy.com.test', 1);

        $this->assertEquals([
            'my-new-proxy.com' => [
                'site' => 'my-new-proxy.com',
                'secured' => ' X',
                'url' => 'https://my-new-proxy.com.test',
                'path' => 'https://127.0.0.1:9443',
            ],
        ], $site->proxies()->all());
    }

    public function test_add_proxy_clears_previous_non_proxy_certificate()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        swap(Configuration::class, $config);

        swap(CommandLine::class, resolve(CommandLineFake::class));

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->fakeSecure('my-new-proxy.com.test');

        // For this to test the correct scenario, we need to ensure the
        // certificate exists but there is not already a proxy Nginx
        // configuration in place.
        $site->assertCertificateExistsWithCounterValue('my-new-proxy.com.test', 0);
        $site->assertNginxNotExists('my-new-proxy.com.test');

        $site->proxyCreate('my-new-proxy.com', 'https://127.0.0.1:9443', true);

        // This shows we created a new certificate.
        $site->assertCertificateExistsWithCounterValue('my-new-proxy.com.test', 1);

        $site->assertNginxExists('my-new-proxy.com.test');

        $this->assertEquals([
            'my-new-proxy.com' => [
                'site' => 'my-new-proxy.com',
                'secured' => ' X',
                'url' => 'https://my-new-proxy.com.test',
                'path' => 'https://127.0.0.1:9443',
            ],
        ], $site->proxies()->all());
    }

    public function test_remove_proxy()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        swap(Configuration::class, $config);

        swap(CommandLine::class, resolve(CommandLineFake::class));

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->assertCertificateNotExists('my-new-proxy.com.test');
        $site->assertNginxNotExists('my-new-proxy.com.test');

        $this->assertEquals([], $site->proxies()->all());

        $site->proxyCreate('my-new-proxy.com', 'https://127.0.0.1:9443', true);

        $this->assertEquals([
            'my-new-proxy.com' => [
                'site' => 'my-new-proxy.com',
                'secured' => ' X',
                'url' => 'https://my-new-proxy.com.test',
                'path' => 'https://127.0.0.1:9443',
            ],
        ], $site->proxies()->all());

        $site->assertCertificateExists('my-new-proxy.com.test');
        $site->assertNginxExists('my-new-proxy.com.test');

        $site->proxyDelete('my-new-proxy.com');

        $site->assertCertificateNotExists('my-new-proxy.com.test');
        $site->assertNginxNotExists('my-new-proxy.com.test');

        $this->assertEquals([], $site->proxies()->all());
    }

    public function test_add_proxy_process_writes_and_loads_a_launch_agent()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        $plistPath = __DIR__.'/output/LaunchAgents/com.laravel.valet.proxy.my-app.test.plist';

        $cli = Mockery::mock(CommandLine::class);
        $cli->shouldReceive('run')->with("id -u '".user()."'")->andReturn("501\n");
        $cli->shouldReceive('run')->with("launchctl enable 'gui/501/com.laravel.valet.proxy.my-app.test'")->once();
        $cli->shouldReceive('run')->with("launchctl bootstrap gui/501 '".$plistPath."'", Mockery::type('callable'))->once();

        swap(Configuration::class, $config);
        swap(CommandLine::class, $cli);

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->proxyProcessCreate('my-app,api.my-app', 'PORT=8100 npm start && echo "<ready>"', '/Users/me/Sites/my-app');

        $plist = file_get_contents($plistPath);

        $this->assertNotFalse(simplexml_load_string($plist));
        $this->assertStringContainsString('<string>com.laravel.valet.proxy.my-app.test</string>', $plist);
        $this->assertStringContainsString('<string>/Users/me/Sites/my-app</string>', $plist);
        $this->assertStringContainsString('<string>PORT=8100 npm start &amp;&amp; echo "&lt;ready&gt;"</string>', $plist);
        $this->assertStringContainsString('<string>'.__DIR__.'/output/Log/my-app.test-process.log</string>', $plist);
        $this->assertSame(
            ['my-app.test' => ['command' => 'PORT=8100 npm start && echo "<ready>"', 'directory' => '/Users/me/Sites/my-app']],
            $site->proxyProcesses()
        );
    }

    public function test_add_proxy_process_removes_the_agent_when_launchd_refuses_it()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        $cli = Mockery::mock(CommandLine::class);
        $cli->shouldReceive('run')->with("id -u '".user()."'")->andReturn("501\n");
        $cli->shouldReceive('run')->with(Mockery::pattern('/^launchctl enable /'))->once();
        $cli->shouldReceive('run')
            ->with(Mockery::pattern('/^launchctl bootstrap /'), Mockery::type('callable'))
            ->once()
            ->andReturnUsing(function ($command, $onError) {
                $onError(5, 'Bootstrap failed: 5: Input/output error');

                return '';
            });

        swap(Configuration::class, $config);
        swap(CommandLine::class, $cli);

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->proxyProcessCreate('my-app', "cmd-\xC3-bad", '/Users/me/Sites/my-app');

        $this->assertFalse($site->hasProxyProcess('my-app'));
    }

    public function test_proxy_process_is_found_by_name_or_by_directory()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        $cli = Mockery::mock(CommandLine::class);
        $cli->shouldReceive('run')->andReturn('501');

        swap(Configuration::class, $config);
        swap(CommandLine::class, $cli);

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        mkdir($app = __DIR__.'/output/my-app & co');
        file_put_contents($app.'/go.mod', "module app\n\nrequire go.laravel.com v0.3.0\n");
        mkdir($phpApp = __DIR__.'/output/php-app');
        touch($phpApp.'/artisan');

        $site->proxyProcessCreate('my-custom-name', 'laravel dev', $app);
        $site->proxyProcessCreate('vite', 'npm run dev', $phpApp);

        $this->assertSame('my-custom-name.test', $site->proxyProcessFor(null, $app));
        $this->assertNull($site->proxyProcessFor(null, __DIR__.'/output'));
        $this->assertNull($site->proxyProcessFor(null, $phpApp));
        $this->assertSame('my-custom-name', $site->proxyProcessFor('my-custom-name', '/anywhere'));
        $this->assertNull($site->proxyProcessFor('my-app', $app));
    }

    public function test_remove_proxy_stops_its_process()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        $plistPath = __DIR__.'/output/LaunchAgents/com.laravel.valet.proxy.my-app.test.plist';

        $cli = Mockery::mock(CommandLine::class);
        $cli->shouldReceive('run')->andReturn('501');

        swap(Configuration::class, $config);
        swap(CommandLine::class, $cli);

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->proxyProcessCreate('my-app', 'npm start', '/Users/me/Sites/my-app');
        $this->assertFileExists($plistPath);

        $site->proxyDelete('my-app');

        $this->assertFileDoesNotExist($plistPath);
        $cli->shouldHaveReceived('run')->with("launchctl bootout gui/501 '".$plistPath."'")->once();
        $cli->shouldHaveReceived('run')->with("launchctl enable 'gui/501/com.laravel.valet.proxy.my-app.test'")->twice();
    }

    public function test_a_refused_restart_keeps_the_existing_agent()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        $plistPath = __DIR__.'/output/LaunchAgents/com.laravel.valet.proxy.my-app.test.plist';
        $bootstrapRefused = false;

        $cli = Mockery::mock(CommandLine::class);
        $cli->shouldReceive('run')
            ->andReturnUsing(function ($command, $onError = null) use (&$bootstrapRefused) {
                if ($bootstrapRefused && $onError && str_starts_with($command, 'launchctl bootstrap ')) {
                    $onError(37, 'Bootstrap failed: 37: Operation already in progress');
                }

                return '501';
            });

        swap(Configuration::class, $config);
        swap(CommandLine::class, $cli);

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->proxyProcessCreate('my-app', 'npm start', '/Users/me/Sites/my-app');
        $site->stopProxyProcesses();

        $bootstrapRefused = true;
        $site->startProxyProcesses();

        $this->assertFileExists($plistPath);
        $this->assertSame(['my-app.test' => ['command' => 'npm start', 'directory' => '/Users/me/Sites/my-app']], $site->proxyProcesses());
    }

    public function test_remove_proxy_moves_its_process_to_another_domain_of_the_proxy()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        $cli = Mockery::mock(CommandLine::class);
        $cli->shouldReceive('run')->andReturn('501');

        swap(Configuration::class, $config);
        swap(CommandLine::class, $cli);

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->proxyCreate('my-app,api.my-app,admin.my-app', 'http://127.0.0.1:8100');
        $site->proxyProcessCreate('my-app,api.my-app,admin.my-app', 'npm start', '/Users/me/Sites/my-app');

        $site->proxyDelete('my-app,api.my-app');

        $this->assertSame(['admin.my-app.test'], array_keys($site->proxyProcesses()));

        $site->proxyDelete('admin.my-app');

        $this->assertSame([], $site->proxyProcesses());
    }

    public function test_stop_and_start_proxy_processes()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        $plistPath = __DIR__.'/output/LaunchAgents/com.laravel.valet.proxy.my-app.test.plist';

        $cli = Mockery::mock(CommandLine::class);
        $cli->shouldReceive('run')->andReturn('501');

        swap(Configuration::class, $config);
        swap(CommandLine::class, $cli);

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->proxyProcessCreate('my-app', 'npm start', '/Users/me/Sites/my-app');

        $site->stopProxyProcesses();

        $this->assertFileExists($plistPath);
        $cli->shouldHaveReceived('run')->with("launchctl bootout gui/501 '".$plistPath."'")->once();
        $cli->shouldHaveReceived('run')->with("launchctl disable 'gui/501/com.laravel.valet.proxy.my-app.test'")->once();

        putenv('PATH=/new/toolchain/bin:'.($path = getenv('PATH')));

        try {
            $site->startProxyProcesses();
        } finally {
            putenv('PATH='.$path);
        }

        $cli->shouldHaveReceived('run')->with("launchctl enable 'gui/501/com.laravel.valet.proxy.my-app.test'")->times(3);
        $cli->shouldHaveReceived('run')->with("launchctl bootstrap gui/501 '".$plistPath."'", Mockery::type('callable'))->twice();
        $this->assertStringContainsString('<string>/new/toolchain/bin:', file_get_contents($plistPath));
        $this->assertSame(['my-app.test' => ['command' => 'npm start', 'directory' => '/Users/me/Sites/my-app']], $site->proxyProcesses());
    }

    public function test_secure_proxy_keeps_a_proxy_a_proxy()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        swap(Configuration::class, $config);
        swap(CommandLine::class, resolve(CommandLineFake::class));

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->proxyCreate('my-app', 'http://127.0.0.1:8100');

        $this->assertTrue($site->secureProxy('my-app.test', true, 30));
        $this->assertSame(30, $site->certificateDays['my-app.test']);
        $this->assertSame('https://my-app.test', $site->proxies()->get('my-app')['url']);
        $this->assertSame('http://127.0.0.1:8100', $site->proxies()->get('my-app')['path']);

        $this->assertTrue($site->secureProxy('my-app.test', false));
        $this->assertSame('http://my-app.test', $site->proxies()->get('my-app')['url']);
        $this->assertSame('http://127.0.0.1:8100', $site->proxies()->get('my-app')['path']);

        $this->assertFalse($site->secureProxy('not-a-proxy.test', true));
    }

    public function test_uninstall_stops_every_proxy_process()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        $cli = Mockery::mock(CommandLine::class);
        $cli->shouldReceive('run')->andReturn('501');

        swap(Configuration::class, $config);
        swap(CommandLine::class, $cli);

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->proxyProcessCreate('one', 'npm start', '/Users/me/Sites/one');
        $site->proxyProcessCreate('two', 'cargo run', '/Users/me/Sites/two');
        touch(__DIR__.'/output/LaunchAgents/com.example.unrelated.plist');

        $site->uninstallProxyProcesses();

        $this->assertSame(['com.example.unrelated.plist'], array_values(array_diff(scandir(__DIR__.'/output/LaunchAgents'), ['.', '..'])));
    }

    public function test_detects_laravel_rust_and_go_apps()
    {
        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $app = function (string $name, string $manifest, bool $withArtisan = false, string $file = 'Cargo.toml'): string {
            mkdir($path = __DIR__.'/output/'.$name);
            file_put_contents($path.'/'.$file, $manifest);

            if ($withArtisan) {
                touch($path.'/artisan');
            }

            return $path;
        };

        $lib = "[package]\nname = \"my-app\"\n\n# Keep `app` as the library name when renaming the package.\n[lib]\nname = \"app\"\n\n";

        $this->assertTrue($site->isLaravelRustOrGoApp($app('rust-app', $lib."[dependencies]\nlaravel-rust = { version = \"0.3\", features = [\"redis\"] }\nserde = \"1\"\n\n[profile.dev]\ndebug = \"line-tables-only\"\n")));
        $this->assertTrue($site->isLaravelRustOrGoApp($app('rust-app-dotted', $lib."[dependencies]\nlaravel-rust.version = \"0.3\"\n")));
        $this->assertTrue($site->isLaravelRustOrGoApp($app('rust-app-table', $lib."[dependencies.laravel-rust]\nversion = \"0.3\"\n")));
        $this->assertTrue($site->isLaravelRustOrGoApp($app('rust-app-root-keys', "lib.name = 'app'\ndependencies.\"laravel-rust\" = \"0.3\"\n")));
        $this->assertFalse($site->isLaravelRustOrGoApp($app('rust-app-other-lib', "[lib]\nname = \"web\"\n\n[dependencies]\nlaravel-rust = \"0.3\"\n")));
        $this->assertFalse($site->isLaravelRustOrGoApp($app('rust-dev-dependency', $lib."[dev-dependencies]\nlaravel-rust = \"0.3\"\n")));
        $this->assertFalse($site->isLaravelRustOrGoApp($app('rust-workspace', $lib."[workspace.dependencies]\nlaravel-rust = \"0.3\"\n")));
        $this->assertFalse($site->isLaravelRustOrGoApp($app('axum-app', $lib."[dependencies]\naxum = \"0.8\"\n")));
        $this->assertFalse($site->isLaravelRustOrGoApp($app('php-app-with-crate', $lib."[dependencies]\nlaravel-rust = \"0.3\"\n", true)));
        $this->assertTrue($site->isLaravelRustOrGoApp($app('go-app', "module app\n\ngo 1.27\n\nrequire go.laravel.com v0.3.0\n", false, 'go.mod')));
        $this->assertTrue($site->isLaravelRustOrGoApp($app('go-app-block', "module app\n\nrequire (\n\tgo.laravel.com v0.3.0\n\tgithub.com/x/y v1.0.0\n)\n", false, 'go.mod')));
        $this->assertFalse($site->isLaravelRustOrGoApp($app('gin-app', "module app\n\nrequire github.com/gin-gonic/gin v1.10.0\n", false, 'go.mod')));
        $this->assertFalse($site->isLaravelRustOrGoApp($app('php-app-with-module', "module app\n\nrequire go.laravel.com v0.3.0\n", true, 'go.mod')));
        $this->assertFalse($site->isLaravelRustOrGoApp(__DIR__.'/output'));
    }

    public function test_link_laravel_rust_or_go_app_proxies_a_free_port_and_runs_laravel_dev()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        $cli = Mockery::mock(CommandLine::class);
        $cli->shouldReceive('run')->andReturn('501');

        swap(Configuration::class, $config);
        swap(CommandLine::class, $cli);

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();
        $site->portsInUse = [8101];

        $site->proxyCreate('other-app', 'http://127.0.0.1:8100');
        @mkdir(__DIR__.'/output/Sites');
        symlink(__DIR__.'/fixtures/Parked/Sites/my-best-site', __DIR__.'/output/Sites/my-app');

        $site->linkLaravelRustOrGo('/Users/me/Sites/my-app', 'my-app', true);

        $this->assertFalse(is_link(__DIR__.'/output/Sites/my-app'));

        $this->assertSame('http://127.0.0.1:8102', $site->proxies()->get('my-app')['path']);
        $this->assertSame('https://my-app.test', $site->proxies()->get('my-app')['url']);
        $this->assertTrue($site->hasProxyProcess('my-app'));
        $this->assertFalse($site->hasProxyProcess('other-app'));

        $plist = file_get_contents(__DIR__.'/output/LaunchAgents/com.laravel.valet.proxy.my-app.test.plist');

        $this->assertStringContainsString("<string>SERVER_PORT=8102 APP_URL='https://my-app.test' laravel dev</string>", $plist);
        $this->assertStringContainsString('<string>/Users/me/Sites/my-app</string>', $plist);

        $site->linkLaravelRustOrGo('/Users/me/Sites/my-app', 'my-app', true);

        $this->assertSame('http://127.0.0.1:8102', $site->proxies()->get('my-app')['path']);
    }

    public function test_remove_multiple_proxies()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        swap(Configuration::class, $config);

        swap(CommandLine::class, resolve(CommandLineFake::class));

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->assertCertificateNotExists('my-new-proxy.com.test');
        $site->assertCertificateNotExists('my-other-new-proxy.com.test');
        $site->assertNginxNotExists('my-new-proxy.com.test');
        $site->assertNginxNotExists('my-other-new-proxy.com.test');

        $this->assertEquals([], $site->proxies()->all());

        $site->proxyCreate('my-new-proxy.com,my-other-new-proxy.com', 'https://127.0.0.1:9443', true);

        $this->assertEquals([
            'my-new-proxy.com' => [
                'site' => 'my-new-proxy.com',
                'secured' => ' X',
                'url' => 'https://my-new-proxy.com.test',
                'path' => 'https://127.0.0.1:9443',
            ],
            'my-other-new-proxy.com' => [
                'site' => 'my-other-new-proxy.com',
                'secured' => ' X',
                'url' => 'https://my-other-new-proxy.com.test',
                'path' => 'https://127.0.0.1:9443',
            ],
        ], $site->proxies()->all());

        $site->assertCertificateExists('my-new-proxy.com.test');
        $site->assertCertificateExists('my-other-new-proxy.com.test');
        $site->assertNginxExists('my-new-proxy.com.test');
        $site->assertNginxExists('my-other-new-proxy.com.test');

        $site->proxyDelete('my-new-proxy.com,my-other-new-proxy.com');

        $site->assertCertificateNotExists('my-new-proxy.com.test');
        $site->assertCertificateNotExists('my-other-new-proxy.com.test');
        $site->assertNginxNotExists('my-new-proxy.com.test');
        $site->assertNginxNotExists('my-other-new-proxy.com.test');

        $this->assertEquals([], $site->proxies()->all());
    }

    public function test_remove_single_proxy_from_multiple_proxies()
    {
        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        swap(Configuration::class, $config);

        swap(CommandLine::class, resolve(CommandLineFake::class));

        /** @var FixturesSiteFake $site */
        $site = resolve(FixturesSiteFake::class);

        $site->useOutput();

        $site->assertCertificateNotExists('my-new-proxy.com.test');
        $site->assertCertificateNotExists('my-other-new-proxy.com.test');
        $site->assertNginxNotExists('my-new-proxy.com.test');
        $site->assertNginxNotExists('my-other-new-proxy.com.test');

        $this->assertEquals([], $site->proxies()->all());

        $site->proxyCreate('my-new-proxy.com,my-other-new-proxy.com', 'https://127.0.0.1:9443', true);

        $this->assertEquals([
            'my-new-proxy.com' => [
                'site' => 'my-new-proxy.com',
                'secured' => ' X',
                'url' => 'https://my-new-proxy.com.test',
                'path' => 'https://127.0.0.1:9443',
            ],
            'my-other-new-proxy.com' => [
                'site' => 'my-other-new-proxy.com',
                'secured' => ' X',
                'url' => 'https://my-other-new-proxy.com.test',
                'path' => 'https://127.0.0.1:9443',
            ],
        ], $site->proxies()->all());

        $site->assertCertificateExists('my-new-proxy.com.test');
        $site->assertCertificateExists('my-other-new-proxy.com.test');
        $site->assertNginxExists('my-new-proxy.com.test');
        $site->assertNginxExists('my-other-new-proxy.com.test');

        $site->proxyDelete('my-new-proxy.com');

        $site->assertCertificateNotExists('my-new-proxy.com.test');
        $site->assertCertificateExists('my-other-new-proxy.com.test');
        $site->assertNginxNotExists('my-new-proxy.com.test');
        $site->assertNginxExists('my-other-new-proxy.com.test');

        $this->assertEquals([
            'my-other-new-proxy.com' => [
                'site' => 'my-other-new-proxy.com',
                'secured' => ' X',
                'url' => 'https://my-other-new-proxy.com.test',
                'path' => 'https://127.0.0.1:9443',
            ],
        ], $site->proxies()->all());
    }

    public function test_gets_site_url_from_directory()
    {
        $config = Mockery::mock(Configuration::class);

        swap(Configuration::class, $config);

        $files = Mockery::mock(Filesystem::class);

        swap(Filesystem::class, $files);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            resolve(Configuration::class),
            resolve(CommandLine::class),
            resolve(Filesystem::class),
        ])->makePartial();

        swap(Site::class, $siteMock);

        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK, 'paths' => ['/Users/name/code']]);

        // site1 and portal.test-site are parked; site2 is linked to a directory
        // outside the parked paths, so only the link lookup can resolve it.
        $files->shouldReceive('isLink')->andReturnUsing(function ($path) {
            return $path === VALET_HOME_PATH.'/Sites/site2';
        });

        $files->shouldReceive('readLink')
            ->with(VALET_HOME_PATH.'/Sites/site2')
            ->andReturn('/Users/name/elsewhere/site2');

        $files->shouldReceive('isDir')->andReturnUsing(function ($path) {
            return in_array($path, [
                '/Users/name/code/site1',
                '/Users/name/code/portal.test-site',
                '/Users/name/elsewhere/site2',
            ]);
        });

        $files->shouldReceive('realpath')->andReturnUsing(function ($path) {
            return $path;
        });

        $siteMock->shouldReceive('host')->andReturn('site1');

        $site = resolve(Site::class);

        $this->assertEquals('site1.test', $site->getSiteUrl('.'));
        $this->assertEquals('site1.test', $site->getSiteUrl('./'));

        $this->assertEquals('site1.test', $site->getSiteUrl('site1'));
        $this->assertEquals('site1.test', $site->getSiteUrl('site1.test'));

        $this->assertEquals('site2.test', $site->getSiteUrl('site2'));
        $this->assertEquals('site2.test', $site->getSiteUrl('site2.test'));

        $this->assertEquals('portal.test-site.test', $site->getSiteUrl('portal.test-site'));
        $this->assertEquals('portal.test-site.test', $site->getSiteUrl('portal.test-site.test'));

        $this->assertEquals('/Users/name/code/site1', $site->getSitePath('site1'));
        $this->assertEquals('/Users/name/elsewhere/site2', $site->getSitePath('site2.test'));
    }

    public function test_it_rejects_site_names_that_are_not_valet_sites()
    {
        $config = Mockery::mock(Configuration::class);

        swap(Configuration::class, $config);

        $files = Mockery::mock(Filesystem::class);

        swap(Filesystem::class, $files);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            resolve(Configuration::class),
            resolve(CommandLine::class),
            resolve(Filesystem::class),
        ])->makePartial();

        swap(Site::class, $siteMock);

        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK, 'paths' => ['/Users/name/code']]);

        $normalizePath = function (string $path): string {
            $segments = [];
            foreach (explode('/', $path) as $segment) {
                if ($segment === '' || $segment === '.') {
                    continue;
                }
                if ($segment === '..') {
                    array_pop($segments);

                    continue;
                }
                $segments[] = $segment;
            }

            return '/'.implode('/', $segments);
        };

        $files->shouldReceive('isLink')->andReturn(false);
        $files->shouldReceive('isDir')->andReturnUsing(function ($path) use ($normalizePath) {
            // Everything that exists on this fake disk: the parked site, and the
            // directories a traversing or empty-name lookup would reach if the guard failed.
            return in_array($normalizePath($path), [
                '/Users/name/code/site1',
                '/Users/name/code',
                '/Users/name',
                $normalizePath(VALET_HOME_PATH.'/Sites'),
                $normalizePath(VALET_HOME_PATH),
            ], true);
        });
        $files->shouldReceive('scandir')->andReturnUsing(function ($path) use ($normalizePath) {
            return $normalizePath($path) === '/Users/name/code' ? ['site1'] : [];
        });
        $files->shouldReceive('realpath')->andReturnUsing(function ($path) use ($normalizePath) {
            return $normalizePath($path);
        });

        $site = resolve(Site::class);

        // A doubled TLD must not resolve to the bare site, and names with empty labels,
        // leading/trailing dots, or traversal segments must all be rejected.
        foreach (['site1.test.test', '..', '..test', '', 'code/site1', './site1', 'site1.', '.site1', 'foo..site1'] as $notASite) {
            $this->assertNull($site->getSitePath($notASite), "[{$notASite}] should not resolve to a path.");

            try {
                $site->getSiteUrl($notASite);

                $this->fail("Expected [{$notASite}] to be rejected by getSiteUrl().");
            } catch (DomainException $e) {
                $this->assertStringContainsString('could not be found', $e->getMessage());
            }
        }
    }

    public function test_it_resolves_duplicate_site_names_in_parked_path_order()
    {
        $config = Mockery::mock(Configuration::class);

        swap(Configuration::class, $config);

        $files = Mockery::mock(Filesystem::class);

        swap(Filesystem::class, $files);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            resolve(Configuration::class),
            resolve(CommandLine::class),
            resolve(Filesystem::class),
        ])->makePartial();

        swap(Site::class, $siteMock);

        $config->shouldReceive('read')->andReturn([
            'tld' => 'test',
            'loopback' => VALET_LOOPBACK,
            'paths' => ['/Users/name/first', '/Users/name/second'],
        ]);

        $files->shouldReceive('isLink')->andReturn(false);
        $files->shouldReceive('isDir')->andReturnUsing(function ($path) {
            return in_array($path, ['/Users/name/first/dupe', '/Users/name/second/dupe']);
        });
        $files->shouldReceive('realpath')->andReturnUsing(function ($path) {
            return $path;
        });

        $site = resolve(Site::class);

        // The server resolves the first registered path first (see Server::sitePath),
        // so a duplicated site name must resolve the same way here.
        $this->assertEquals('/Users/name/first/dupe', $site->getSitePath('dupe'));
    }

    public function test_it_ignores_a_link_whose_target_is_missing()
    {
        $config = Mockery::mock(Configuration::class);

        swap(Configuration::class, $config);

        $files = Mockery::mock(Filesystem::class);

        swap(Filesystem::class, $files);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            resolve(Configuration::class),
            resolve(CommandLine::class),
            resolve(Filesystem::class),
        ])->makePartial();

        swap(Site::class, $siteMock);

        $config->shouldReceive('read')->andReturn([
            'tld' => 'test',
            'loopback' => VALET_LOOPBACK,
            'paths' => ['/Users/name/code'],
        ]);

        $files->shouldReceive('isLink')->andReturnUsing(function ($path) {
            return $path === VALET_HOME_PATH.'/Sites/blog';
        });
        $files->shouldReceive('readLink')->andReturn('/Users/name/deleted/blog');
        $files->shouldReceive('isDir')->andReturnUsing(function ($path) {
            return $path === '/Users/name/code/blog';
        });
        $files->shouldReceive('realpath')->andReturnUsing(function ($path) {
            return $path;
        });

        $site = resolve(Site::class);

        // A stale link must not mask a parked site of the same name.
        $this->assertEquals('/Users/name/code/blog', $site->getSitePath('blog'));
    }

    public function test_it_resolves_site_names_case_insensitively()
    {
        $config = Mockery::mock(Configuration::class);

        swap(Configuration::class, $config);

        $files = Mockery::mock(Filesystem::class);

        swap(Filesystem::class, $files);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            resolve(Configuration::class),
            resolve(CommandLine::class),
            resolve(Filesystem::class),
        ])->makePartial();

        swap(Site::class, $siteMock);

        $config->shouldReceive('read')->andReturn([
            'tld' => 'test',
            'loopback' => VALET_LOOPBACK,
            'paths' => ['/Users/name/code'],
        ]);

        // Case-sensitive fake disk: only exact-case 'MySite' and 'MyLinkedSite' exist.
        $files->shouldReceive('isLink')->andReturnUsing(function ($path) {
            return $path === VALET_HOME_PATH.'/Sites/MyLinkedSite';
        });
        $files->shouldReceive('readLink')
            ->with(VALET_HOME_PATH.'/Sites/MyLinkedSite')
            ->andReturn('/Users/name/elsewhere/MyLinkedSite');
        $files->shouldReceive('isDir')->andReturnUsing(function ($path) {
            return in_array($path, [
                VALET_HOME_PATH.'/Sites',
                '/Users/name/code',
                '/Users/name/code/MySite',
                '/Users/name/elsewhere/MyLinkedSite',
            ], true);
        });
        $files->shouldReceive('scandir')->andReturnUsing(function ($path) {
            if ($path === VALET_HOME_PATH.'/Sites') {
                return ['MyLinkedSite'];
            }

            if ($path === '/Users/name/code') {
                return ['MySite'];
            }

            return [];
        });
        $files->shouldReceive('realpath')->andReturnUsing(function ($path) {
            return $path;
        });

        $site = resolve(Site::class);

        $this->assertEquals('/Users/name/code/MySite', $site->getSitePath('mysite'));
        $this->assertEquals('/Users/name/code/MySite', $site->getSitePath('MySite'));
        $this->assertEquals('/Users/name/code/MySite', $site->getSitePath('MYSITE.TEST'));
        $this->assertEquals('MySite.test', $site->getSiteUrl('mysite'));
        $this->assertEquals('/Users/name/elsewhere/MyLinkedSite', $site->getSitePath('mylinkedsite'));
    }

    public function test_it_resolves_canonical_site_name_on_case_insensitive_filesystem()
    {
        $config = Mockery::mock(Configuration::class);

        swap(Configuration::class, $config);

        $files = Mockery::mock(Filesystem::class);

        swap(Filesystem::class, $files);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            resolve(Configuration::class),
            resolve(CommandLine::class),
            resolve(Filesystem::class),
        ])->makePartial();

        swap(Site::class, $siteMock);

        $config->shouldReceive('read')->andReturn([
            'tld' => 'test',
            'loopback' => VALET_LOOPBACK,
            'paths' => ['/Users/name/code'],
        ]);

        // Default APFS fake disk: isDir returns true for any casing, realpath echoes requested casing.
        $files->shouldReceive('isLink')->andReturn(false);
        $files->shouldReceive('isDir')->andReturnUsing(function ($path) {
            $lower = strtolower($path);

            return in_array($lower, [
                strtolower(VALET_HOME_PATH.'/Sites'),
                '/users/name/code',
                '/users/name/code/mysite',
            ], true);
        });
        $files->shouldReceive('scandir')->andReturnUsing(function ($path) {
            if ($path === '/Users/name/code') {
                return ['MySite'];
            }

            return [];
        });
        $files->shouldReceive('realpath')->andReturnUsing(function ($path) {
            return $path;
        });

        $site = resolve(Site::class);

        $this->assertEquals('/Users/name/code/MySite', $site->getSitePath('mysite'));
        $this->assertEquals('/Users/name/code/MySite', $site->getSitePath('MYSITE'));
        $this->assertEquals('MySite.test', $site->getSiteUrl('mysite'));
        $this->assertEquals('MySite.test', $site->getSiteUrl('MYSITE'));
        $this->assertEquals('MySite.test', $site->getSiteUrl('mysite.test'));
        $this->assertEquals('api.MySite.test', $site->getSiteUrl('API.MySite'));
        $this->assertEquals('api.MySite.test', $site->getSiteUrl('API.mysite'));
    }

    public function test_it_resolves_subdomains_to_parent_site()
    {
        $config = Mockery::mock(Configuration::class);

        swap(Configuration::class, $config);

        $files = Mockery::mock(Filesystem::class);

        swap(Filesystem::class, $files);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            resolve(Configuration::class),
            resolve(CommandLine::class),
            resolve(Filesystem::class),
        ])->makePartial();

        swap(Site::class, $siteMock);

        $config->shouldReceive('read')->andReturn([
            'tld' => 'test',
            'loopback' => VALET_LOOPBACK,
            'paths' => ['/Users/name/code'],
        ]);

        $files->shouldReceive('isLink')->andReturn(false);
        $files->shouldReceive('isDir')->andReturnUsing(function ($path) {
            return in_array($path, [
                VALET_HOME_PATH.'/Sites',
                '/Users/name/code',
                '/Users/name/code/my-site',
                '/Users/name/code/child.my-site',
            ], true);
        });
        $files->shouldReceive('scandir')->andReturnUsing(function ($path) {
            if ($path === '/Users/name/code') {
                return ['my-site', 'child.my-site'];
            }

            return [];
        });
        $files->shouldReceive('realpath')->andReturnUsing(function ($path) {
            return $path;
        });
        $files->shouldReceive('exists')->andReturnUsing(function ($path) {
            return in_array($path, [
                '/Users/name/code/my-site/.valetrc',
                '/Users/name/code/child.my-site/.valetrc',
            ], true);
        });
        $files->shouldReceive('get')->andReturnUsing(function ($path) {
            if ($path === '/Users/name/code/my-site/.valetrc') {
                return "php=php@8.2\n";
            }

            if ($path === '/Users/name/code/child.my-site/.valetrc') {
                return "php=php@8.3\n";
            }

            return '';
        });

        $site = resolve(Site::class);

        // Subdomain with no direct directory falls back to parent site
        $this->assertEquals('/Users/name/code/my-site', $site->getSitePath('api.my-site'));
        $this->assertEquals('/Users/name/code/my-site', $site->getSitePath('api.my-site.test'));
        $this->assertEquals('api.my-site.test', $site->getSiteUrl('api.my-site'));
        $this->assertEquals('api.my-site.test', $site->getSiteUrl('API.my-site'));
        $this->assertEquals('api.my-site.test', $site->getSiteUrl('API.MY-SITE.TEST'));
        $this->assertEquals('php@8.2', $site->phpRcVersion('api.my-site'));

        // Direct same-named child site resolves its own directory and php version
        $this->assertEquals('/Users/name/code/child.my-site', $site->getSitePath('child.my-site'));
        $this->assertEquals('php@8.3', $site->phpRcVersion('child.my-site'));
    }

    public function test_get_site_url_and_get_site_path_read_config_once()
    {
        $config = Mockery::mock(Configuration::class);

        swap(Configuration::class, $config);

        $files = Mockery::mock(Filesystem::class);

        swap(Filesystem::class, $files);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            resolve(Configuration::class),
            resolve(CommandLine::class),
            resolve(Filesystem::class),
        ])->makePartial();

        swap(Site::class, $siteMock);

        $config->shouldReceive('read')
            ->times(2)
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK, 'paths' => ['/Users/name/code']]);

        $files->shouldReceive('isLink')->andReturn(false);
        $files->shouldReceive('isDir')->andReturnUsing(function ($path) {
            return $path === '/Users/name/code/site1';
        });
        $files->shouldReceive('realpath')->andReturnUsing(function ($path) {
            return $path;
        });

        $site = resolve(Site::class);

        $this->assertEquals('site1.test', $site->getSiteUrl('site1.test'));
        $this->assertEquals('/Users/name/code/site1', $site->getSitePath('site1.test'));
    }

    public function test_it_throws_getting_nonexistent_site()
    {
        $this->expectException(DomainException::class);
        $config = Mockery::mock(Configuration::class);

        swap(Configuration::class, $config);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            resolve(Configuration::class),
            resolve(CommandLine::class),
            resolve(Filesystem::class),
        ])->makePartial();

        swap(Site::class, $siteMock);

        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK, 'paths' => []]);

        $siteMock->shouldReceive('parked')->andReturn(collect());
        $siteMock->shouldReceive('links')->andReturn(collect([]));
        $siteMock->shouldReceive('host')->andReturn('site1');

        $site = resolve(Site::class);
        $this->assertEquals(false, $site->getSiteUrl('site3'));
    }

    public function test_isolation_will_persist_when_adding_ssl_certificate()
    {
        $files = Mockery::mock(Filesystem::class);
        $config = Mockery::mock(Configuration::class);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            $config,
            Mockery::mock(CommandLine::class),
            $files,
        ])->makePartial();

        swap(Site::class, $siteMock);

        $siteMock->shouldReceive('unsecure');
        $files->shouldReceive('ensureDirExists');
        $files->shouldReceive('putAsUser');
        $siteMock->shouldReceive('createCa');
        $siteMock->shouldReceive('createCertificate');
        $siteMock->shouldReceive('buildSecureNginxServer');

        // If site has an isolated PHP version for the site, it would replace .sock file
        $siteMock->shouldReceive('customPhpVersion')->with('site1.test')->andReturn('73')->once();
        $siteMock->shouldReceive('replaceSockFile')->withArgs([Mockery::any(), '73'])->once();
        resolve(Site::class)->secure('site1.test');

        // For sites without an isolated PHP version, nothing should be replaced
        $siteMock->shouldReceive('customPhpVersion')->with('site2.test')->andReturn(null)->once();
        $siteMock->shouldNotReceive('replaceSockFile');
        resolve(Site::class)->secure('site2.test');
    }

    public function test_isolation_will_persist_when_removing_ssl_certificate()
    {
        $files = Mockery::mock(Filesystem::class);
        $config = Mockery::mock(Configuration::class);
        $cli = Mockery::mock(CommandLine::class);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            $config,
            $cli,
            $files,
        ])->makePartial();

        swap(Site::class, $siteMock);

        $cli->shouldReceive('run');
        $files->shouldReceive('exists')->andReturn(false);

        // If a site has an isolated PHP version, there should still be a custom nginx site config
        $siteMock->shouldReceive('customPhpVersion')->with('site1.test')->andReturn('73')->once();
        $siteMock->shouldReceive('isolate')->withArgs(['site1.test', '73'])->once();
        resolve(Site::class)->unsecure('site1.test');

        // If a site doesn't have an isolated PHP version, there should no longer be a custom nginx site config
        $siteMock->shouldReceive('customPhpVersion')->with('site2.test')->andReturn(null)->once();
        $siteMock->shouldNotReceive('isolate');
        resolve(Site::class)->unsecure('site2.test');
    }

    public function test_php_version_returns_correct_version_for_site()
    {
        $files = Mockery::mock(Filesystem::class);
        $files->shouldReceive('exists')->andReturn(false);

        $brew = Mockery::mock(Brew::class);
        $brew->shouldReceive('linkedPhp')->andReturn('php@8.1');

        swap(Brew::class, $brew);

        $site = Mockery::mock(Site::class, [
            resolve(Brew::class),
            Mockery::mock(Configuration::class),
            Mockery::mock(CommandLine::class),
            $files,
        ])->makePartial();
        $site->shouldReceive('customPhpVersion')->with('site1.test')->andReturn('73')->once();
        $site->shouldReceive('customPhpVersion')->with('site2.test')->andReturn(null)->once();

        swap(Site::class, $site);

        $phpVersion = $site->brew->linkedPhp();

        $this->assertEquals('php@7.3', $site->getPhpVersion('site1.test'));
        $this->assertEquals($phpVersion, $site->getPhpVersion('site2.test'));
    }

    public function test_can_install_nginx_site_config_for_specific_php_version()
    {
        $files = Mockery::mock(Filesystem::class);
        $config = Mockery::mock(Configuration::class);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            $config,
            resolve(CommandLine::class),
            $files,
        ])->makePartial();

        $config->shouldReceive('read')
            ->andReturn(['tld' => 'test', 'loopback' => VALET_LOOPBACK]);

        // If Nginx config exists for the site, modify exising config
        $files->shouldReceive('exists')->once()->with($siteMock->nginxPath('site1.test'))->andReturn(true);

        $files->shouldReceive('get')
            ->once()
            ->with($siteMock->nginxPath('site1.test'))
            ->andReturn('# '.ISOLATED_PHP_VERSION.'=php@7.4'.PHP_EOL.'server { fastcgi_pass: valet74.sock }');

        $files->shouldReceive('putAsUser')
            ->once()
            ->withArgs([
                $siteMock->nginxPath('site1.test'),
                '# '.ISOLATED_PHP_VERSION.'=php@8.0'.PHP_EOL.'server { fastcgi_pass: valet80.sock }',
            ]);

        $siteMock->isolate('site1.test', 'php@8.0');

        // When no Nginx file exists, it will create a new config file from the template
        $files->shouldReceive('exists')->once()->with($siteMock->nginxPath('site2.test'))->andReturn(false);
        $files->shouldReceive('getStub')
            ->once()
            ->with('site.valet.conf')
            ->andReturn(file_get_contents(__DIR__.'/../cli/stubs/site.valet.conf'));

        $files->shouldReceive('putAsUser')
            ->once()
            ->withArgs([
                $siteMock->nginxPath('site2.test'),
                Mockery::on(function ($argument) {
                    return preg_match('/^# '.ISOLATED_PHP_VERSION.'=php@8.0/', $argument)
                        && preg_match('#fastcgi_pass "unix:.*/valet80.sock#', $argument)
                        && strpos($argument, 'server_name site2.test www.site2.test *.site2.test;') !== false
                        && strpos($argument, 'listen 127.0.0.1:80;') !== false
                        && strpos($argument, 'listen [::1]:80;') !== false;
                }),
            ]);

        $siteMock->isolate('site2.test', 'php@8.0');
    }

    public function test_custom_loopback_does_not_clobber_ipv6_listener()
    {
        /** @var Site $site */
        $site = resolve(Site::class);

        $rewritten = $site->replaceOldLoopbackWithNew(
            file_get_contents(__DIR__.'/../cli/stubs/secure.valet.conf'),
            'VALET_LOOPBACK',
            '10.0.0.1'
        );

        // The custom IPv4 loopback listener is activated...
        $this->assertStringContainsString('listen 10.0.0.1:443 ssl;', $rewritten);
        // ...without disturbing the always-on IPv6 listener.
        $this->assertStringContainsString('listen [::1]:443 ssl;', $rewritten);
    }

    public function test_secure_proxy_stub_includes_share_server_block()
    {
        /** @var Site $site */
        $site = resolve(Site::class);

        $contents = file_get_contents(__DIR__.'/../cli/stubs/secure.proxy.valet.conf');

        // The port-60 server block is what `valet share` tunnels to.
        $this->assertStringContainsString('listen 127.0.0.1:60;', $contents);
        $this->assertStringContainsString('listen [::1]:60;', $contents);

        // A custom loopback must activate the port-60 listener too.
        $rewritten = $site->replaceOldLoopbackWithNew($contents, 'VALET_LOOPBACK', '10.0.0.1');
        $this->assertStringContainsString('listen 10.0.0.1:60;', $rewritten);
    }

    public function test_it_removes_isolation()
    {
        $files = Mockery::mock(Filesystem::class);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            resolve(Configuration::class),
            resolve(CommandLine::class),
            $files,
        ])->makePartial();

        swap(Site::class, $siteMock);

        // SSL Site
        $files->shouldReceive('exists')->once()->with($siteMock->certificatesPath('site1.test', 'crt'))->andReturn(true);
        $files->shouldReceive('putAsUser')->withArgs([$siteMock->nginxPath('site1.test'), Mockery::any()])->once();
        $siteMock->shouldReceive('buildSecureNginxServer')->once()->with('site1.test');
        resolve(Site::class)->removeIsolation('site1.test');

        // Non-SSL Site
        $files->shouldReceive('exists')->once()->with($siteMock->certificatesPath('site2.test', 'crt'))->andReturn(false);
        $files->shouldReceive('unlink')->with($siteMock->nginxPath('site2.test'))->once();
        $siteMock->shouldNotReceive('buildSecureNginxServer')->with('site2.test');
        resolve(Site::class)->removeIsolation('site2.test');
    }

    public function test_retrieves_custom_php_version_from_nginx_config()
    {
        $files = Mockery::mock(Filesystem::class);

        $siteMock = Mockery::mock(Site::class, [
            resolve(Brew::class),
            resolve(Configuration::class),
            resolve(CommandLine::class),
            $files,
        ])->makePartial();

        swap(Site::class, $siteMock);

        // Site with isolated PHP version
        $files->shouldReceive('exists')->once()->with($siteMock->nginxPath('site1.test'))->andReturn(true);
        $files->shouldReceive('get')
            ->once()
            ->with($siteMock->nginxPath('site1.test'))
            ->andReturn('# '.ISOLATED_PHP_VERSION.'=php@7.4');
        $this->assertEquals('74', resolve(Site::class)->customPhpVersion('site1.test'));

        // Site without any custom nginx config
        $files->shouldReceive('exists')->once()->with($siteMock->nginxPath('site2.test'))->andReturn(false);
        $files->shouldNotReceive('get')->with($siteMock->nginxPath('site2.test'));
        $this->assertEquals(null, resolve(Site::class)->customPhpVersion('site2.test'));

        // Site with a custom nginx config, but doesn't have the header
        $files->shouldReceive('exists')->once()->with($siteMock->nginxPath('site3.test'))->andReturn(true);
        $files->shouldReceive('get')
            ->once()
            ->with($siteMock->nginxPath('site3.test'))
            ->andReturn('server { }');
        $this->assertEquals(null, resolve(Site::class)->customPhpVersion('site3.test'));
    }

    public function test_replace_sock_file_in_nginx_config()
    {
        $site = resolve(Site::class);

        // When switching to php71, valet71.sock should be replaced with valet.sock;
        // isolation header should be prepended
        $this->assertEquals(
            '# '.ISOLATED_PHP_VERSION.'=71'.PHP_EOL.'server { fastcgi_pass: valet71.sock }',
            $site->replaceSockFile('server { fastcgi_pass: valet71.sock }', '71')
        );

        // When switching to php72, valet.sock should be replaced with valet72.sock
        $this->assertEquals(
            '# '.ISOLATED_PHP_VERSION.'=72'.PHP_EOL.'server { fastcgi_pass: valet72.sock }',
            $site->replaceSockFile('server { fastcgi_pass: valet.sock }', '72')
        );

        // When switching to php73 from php72, valet72.sock should be replaced with valet73.sock;
        // isolation header should be updated to php@7.3
        $this->assertEquals(
            '# '.ISOLATED_PHP_VERSION.'=73'.PHP_EOL.'server { fastcgi_pass: valet73.sock }',
            $site->replaceSockFile('# '.ISOLATED_PHP_VERSION.'=72'.PHP_EOL.'server { fastcgi_pass: valet72.sock }', '73')
        );

        // When switching to php72 from php74, valet72.sock should be replaced with valet74.sock;
        // isolation header should be updated to php@7.4
        $this->assertEquals(
            '# '.ISOLATED_PHP_VERSION.'=php@7.4'.PHP_EOL.'server { fastcgi_pass: valet74.sock }',
            $site->replaceSockFile('# '.ISOLATED_PHP_VERSION.'=72'.PHP_EOL.'server { fastcgi_pass: valet.sock }', 'php@7.4')
        );
    }

    public function test_it_returns_secured_sites()
    {
        $files = Mockery::mock(Filesystem::class);
        $files->shouldReceive('scandir')
            ->once()
            ->andReturn(['helloworld.tld.crt', '.DS_Store']);

        swap(Filesystem::class, $files);

        $site = resolve(Site::class);
        $sites = $site->secured();

        $this->assertSame(['helloworld.tld'], $sites);
    }

    public function test_it_returns_true_if_a_site_is_secured()
    {
        $files = Mockery::mock(Filesystem::class);
        $files->shouldReceive('scandir')
            ->once()
            ->andReturn(['helloworld.tld.crt', '.DS_Store']);

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('read')
            ->once()
            ->andReturn(['tld' => 'tld']);

        swap(Filesystem::class, $files);
        swap(Configuration::class, $config);

        $site = resolve(Site::class);

        $this->assertTrue($site->isSecured('helloworld'));
    }

    public function test_it_can_read_valet_rc_files()
    {
        resolve(Configuration::class)->addPath(__DIR__.'/fixtures/Parked/Sites');
        $site = resolve(Site::class);

        $this->assertEquals([
            'item' => 'value',
            'php' => 'php@8.0',
            'other_item' => 'othervalue',
        ], $site->valetRc('site-w-valetrc-1'));

        $this->assertEquals([
            'php' => 'php@8.1',
        ], $site->valetRc('site-w-valetrc-2'));

        $this->assertEquals([
            'item' => 'value',
            'php' => 'php@8.2',
        ], $site->valetRc('site-w-valetrc-3'));
    }

    public function test_it_can_read_php_rc_version()
    {
        resolve(Configuration::class)->addPath(__DIR__.'/fixtures/Parked/Sites');
        $site = resolve(Site::class);

        $this->assertEquals('php@8.1', $site->phpRcVersion('site-w-valetphprc-1'));
        $this->assertEquals('php@8.0', $site->phpRcVersion('site-w-valetphprc-2'));
        $this->assertEquals(null, $site->phpRcVersion('my-best-site'));
        $this->assertEquals(null, $site->phpRcVersion('non-existent-site'));
        $this->assertEquals('php@8.0', $site->phpRcVersion('site-w-valetrc-1'));
        $this->assertEquals('php@8.1', $site->phpRcVersion('site-w-valetrc-2'));
        $this->assertEquals('php@8.2', $site->phpRcVersion('site-w-valetrc-3'));
        $this->assertEquals('php@8.2', $site->phpRcVersion('blabla', __DIR__.'/fixtures/Parked/Sites/site-w-valetrc-3'));
    }

    public function test_it_can_get_site_path()
    {
        resolve(Configuration::class)->addPath(__DIR__.'/fixtures/Parked/Sites');
        $site = resolve(Site::class);
        $files = resolve(Filesystem::class);

        $this->assertEquals(__DIR__.'/fixtures/Parked/Sites/my-best-site', $site->getSitePath('my-best-site'));
        $this->assertEquals(__DIR__.'/fixtures/Parked/Sites/my-best-site', $site->getSitePath('my-best-site.test'));
        $this->assertNull($site->getSitePath('non-existent-site'));

        $files->ensureDirExists($site->sitesPath(), user());
        $linkPath = $site->sitesPath('my-linked-site');
        $files->symlink(__DIR__.'/fixtures/Parked/Sites/my-best-site', $linkPath);

        try {
            $this->assertEquals(__DIR__.'/fixtures/Parked/Sites/my-best-site', $site->getSitePath('my-linked-site'));
            $this->assertEquals(__DIR__.'/fixtures/Parked/Sites/my-best-site', $site->getSitePath('my-linked-site.test'));
        } finally {
            $files->unlink($linkPath);
        }
    }

    public function test_it_returns_null_when_composer_file_is_missing()
    {
        $files = Mockery::mock(Filesystem::class);
        $files->shouldReceive('exists')
            ->once()
            ->with('/sites/my-site/composer.json')
            ->andReturn(false);

        $brew = Mockery::mock(Brew::class);
        $brew->shouldNotReceive('linkedPhp');
        $brew->shouldNotReceive('supportedPhpVersions');

        $site = new Site(
            $brew,
            Mockery::mock(Configuration::class),
            Mockery::mock(CommandLine::class),
            $files
        );

        $this->assertNull($site->phpComposerVersion('my-site', '/sites/my-site'));
    }

    public function test_it_returns_current_version_when_linked_php_satisfies_composer_constraint()
    {
        $files = $this->filesWithComposerPhp('^8.2');

        $brew = Mockery::mock(Brew::class);
        $brew->shouldReceive('linkedPhp')
            ->once()
            ->andReturn('php@8.4');
        $brew->shouldNotReceive('supportedPhpVersions');

        $site = new Site(
            $brew,
            Mockery::mock(Configuration::class),
            Mockery::mock(CommandLine::class),
            $files
        );

        $this->assertSame('php@8.4', $site->phpComposerVersion('my-site', '/sites/my-site'));
    }

    public function test_it_uses_semver_to_find_lowest_supported_composer_php_version()
    {
        $files = $this->filesWithComposerPhp('>=8.1');

        $brew = Mockery::mock(Brew::class);
        $brew->shouldReceive('linkedPhp')
            ->once()
            ->andReturn('php@8.0');
        $brew->shouldReceive('supportedPhpVersions')
            ->once()
            ->andReturn(collect([
                'php@8.3',
                'php@8.2',
                'php@8.1',
                'php@8.0',
            ]));

        $site = new Site(
            $brew,
            Mockery::mock(Configuration::class),
            Mockery::mock(CommandLine::class),
            $files
        );

        $this->assertSame('php@8.1', $site->phpComposerVersion('my-site', '/sites/my-site'));
    }

    public function test_it_resolves_compound_composer_semver_constraints()
    {
        $files = $this->filesWithComposerPhp('^7.4 || ^8.0');

        $brew = Mockery::mock(Brew::class);
        $brew->shouldReceive('linkedPhp')
            ->once()
            ->andReturn('php@7.3');
        $brew->shouldReceive('supportedPhpVersions')
            ->once()
            ->andReturn(collect([
                'php@8.2',
                'php@8.1',
                'php@7.4',
                'php@7.3',
            ]));

        $site = new Site(
            $brew,
            Mockery::mock(Configuration::class),
            Mockery::mock(CommandLine::class),
            $files
        );

        $this->assertSame('php@7.4', $site->phpComposerVersion('my-site', '/sites/my-site'));
    }

    public function test_it_resolves_composer_semver_with_upper_bound_constraint()
    {
        $files = $this->filesWithComposerPhp('^8.0 <=8.3');

        $brew = Mockery::mock(Brew::class);
        $brew->shouldReceive('linkedPhp')
            ->once()
            ->andReturn('php@8.4');
        $brew->shouldReceive('supportedPhpVersions')
            ->once()
            ->andReturn(collect([
                'php@8.4',
                'php@8.3',
                'php@8.2',
            ]));

        $site = new Site(
            $brew,
            Mockery::mock(Configuration::class),
            Mockery::mock(CommandLine::class),
            $files
        );

        $this->assertSame('php@8.2', $site->phpComposerVersion('my-site', '/sites/my-site'));
    }

    public function test_it_returns_null_when_no_supported_php_versions_match_composer_constraint()
    {
        $files = $this->filesWithComposerPhp('^7.4');

        $brew = Mockery::mock(Brew::class);
        $brew->shouldReceive('linkedPhp')
            ->once()
            ->andReturn('php@8.2');
        $brew->shouldReceive('supportedPhpVersions')
            ->once()
            ->andReturn(collect([
                'php@8.3',
                'php@8.2',
                'php@8.1',
                'php',
            ]));

        $site = new Site(
            $brew,
            Mockery::mock(Configuration::class),
            Mockery::mock(CommandLine::class),
            $files
        );

        $this->assertNull($site->phpComposerVersion('my-site', '/sites/my-site'));
    }

    public function test_it_handles_malformed_composer_json_in_php_composer_version()
    {
        $files = Mockery::mock(Filesystem::class);
        $files->shouldReceive('exists')
            ->once()
            ->with('/sites/my-site/composer.json')
            ->andReturn(true);
        $files->shouldReceive('get')
            ->once()
            ->with('/sites/my-site/composer.json')
            ->andReturn('{"require": {"php": "^8.1"');

        $brew = Mockery::mock(Brew::class);
        $brew->shouldNotReceive('linkedPhp');
        $brew->shouldNotReceive('supportedPhpVersions');

        $site = new Site(
            $brew,
            Mockery::mock(Configuration::class),
            Mockery::mock(CommandLine::class),
            $files
        );

        $this->assertNull($site->phpComposerVersion('my-site', '/sites/my-site'));
    }

    public function test_it_handles_malformed_constraint_in_php_composer_version()
    {
        $files = $this->filesWithComposerPhp('abc7.4sss');

        $brew = Mockery::mock(Brew::class);
        $brew->shouldReceive('linkedPhp')
            ->once()
            ->andReturn('php@8.2');

        $site = new Site(
            $brew,
            Mockery::mock(Configuration::class),
            Mockery::mock(CommandLine::class),
            $files
        );

        $this->assertNull($site->phpComposerVersion('my-site', '/sites/my-site'));
    }

    public function test_it_returns_null_when_linked_php_cannot_be_determined()
    {
        $files = $this->filesWithComposerPhp('^8.1');

        $brew = Mockery::mock(Brew::class);
        $brew->shouldReceive('linkedPhp')
            ->once()
            ->andThrow(new DomainException('Unable to determine linked PHP'));
        $brew->shouldNotReceive('supportedPhpVersions');

        $site = new Site(
            $brew,
            Mockery::mock(Configuration::class),
            Mockery::mock(CommandLine::class),
            $files
        );

        $this->assertNull($site->phpComposerVersion('my-site', '/sites/my-site'));
    }

    protected function filesWithComposerPhp($phpConstraint)
    {
        $files = Mockery::mock(Filesystem::class);
        $files->shouldReceive('exists')
            ->once()
            ->with('/sites/my-site/composer.json')
            ->andReturn(true);
        $files->shouldReceive('get')
            ->once()
            ->with('/sites/my-site/composer.json')
            ->andReturn(json_encode([
                'require' => [
                    'php' => $phpConstraint,
                ],
            ]));

        return $files;
    }
}

class CommandLineFake extends CommandLine
{
    public function runCommand(string $command, ?callable $onError = null): string
    {
        // noop
        //
        // This lets us pretend like every command executes correctly
        // so we can (elsewhere) ensure the things we meant to do
        // (like "create a certificate") look like they
        // happened without actually running any
        // commands for real.

        return 'hooray!';
    }
}

class FixturesSiteFake extends Site
{
    private $valetHomePath;

    private $crtCounter = 0;

    public function valetHomePath(): string
    {
        if (! isset($this->valetHomePath)) {
            throw new RuntimeException(static::class.' needs to be configured using useFixtures or useOutput');
        }

        return $this->valetHomePath;
    }

    public array $portsInUse = [];

    public array $certificateDays = [];

    public function launchAgentsPath(?string $additionalPath = null): string
    {
        return $this->valetHomePath().'/LaunchAgents'.($additionalPath ? '/'.$additionalPath : '');
    }

    public function isPortInUse(int $port): bool
    {
        return in_array($port, $this->portsInUse);
    }

    /**
     * Use a named fixture (tests/fixtures/[Name]) for this
     * instance of the Site.
     */
    public function useFixture($fixtureName)
    {
        $this->valetHomePath = __DIR__.'/fixtures/'.$fixtureName;
    }

    /**
     * Use the output directory (tests/output) for this instance
     * of the Site.
     */
    public function useOutput()
    {
        $this->valetHomePath = __DIR__.'/output';
    }

    public function createCa(int $caExpireInDays): void
    {
        // noop
        //
        // Most of our certificate testing is primitive and not super
        // "correct" so we're not going to even bother creating the
        // CA for our faked Site.
    }

    public function createCertificate(string $urlWithTld, int $caExpireInDays): void
    {
        // We're not actually going to generate a real certificate
        // here. We are going to do something basic to include
        // the URL and a counter so we can see if this
        // method was called when we expect and also
        // ensure a file is written out in the
        // expected and correct place.

        $crtPath = $this->certificatesPath($urlWithTld, 'crt');
        $keyPath = $this->certificatesPath($urlWithTld, 'key');

        $counter = $this->crtCounter++;
        $this->certificateDays[$urlWithTld] = $caExpireInDays;

        file_put_contents($crtPath, 'crt:'.$urlWithTld.':'.$counter);
        file_put_contents($keyPath, 'key:'.$urlWithTld.':'.$counter);
    }

    public function fakeSecure($urlWithTld)
    {
        // This method is just used to ensure we all understand that we are
        // forcing a fake creation of a URL (including .tld) and passes
        // through to createCertificate() directly.
        $this->files->ensureDirExists($this->certificatesPath(), user());
        $this->createCertificate($urlWithTld, 368);
    }

    public function assertNginxExists($urlWithTld)
    {
        SiteTest::assertFileExists($this->nginxPath($urlWithTld));
    }

    public function assertNginxNotExists($urlWithTld)
    {
        SiteTest::assertFileDoesNotExist($this->nginxPath($urlWithTld));
    }

    public function assertCertificateExists($urlWithTld)
    {
        SiteTest::assertFileExists($this->certificatesPath($urlWithTld, 'crt'));
        SiteTest::assertFileExists($this->certificatesPath($urlWithTld, 'key'));
    }

    public function assertCertificateNotExists($urlWithTld)
    {
        SiteTest::assertFileDoesNotExist($this->certificatesPath($urlWithTld, 'crt'));
        SiteTest::assertFileDoesNotExist($this->certificatesPath($urlWithTld, 'key'));
    }

    public function assertCertificateExistsWithCounterValue($urlWithTld, $counter)
    {
        // Simple test to assert the certificate for the specified
        // URL (including .tld) exists and has the expected
        // fake contents.

        $this->assertCertificateExists($urlWithTld);

        $crtPath = $this->certificatesPath($urlWithTld, 'crt');
        $keyPath = $this->certificatesPath($urlWithTld, 'key');

        SiteTest::assertEquals('crt:'.$urlWithTld.':'.$counter, file_get_contents($crtPath));
        SiteTest::assertEquals('key:'.$urlWithTld.':'.$counter, file_get_contents($keyPath));
    }
}

class StubForRemovingLinks extends Site
{
    public function sitesPath(?string $additionalPath = null): string
    {
        return __DIR__.'/output'.($additionalPath ? '/'.$additionalPath : '');
    }
}
