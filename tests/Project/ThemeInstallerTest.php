<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Tests\Project;

use Cowprod\DevMcp\Project\ThemeInstaller;
use Cowprod\DevMcp\Project\ThemeCatalogue;
use Cowprod\DevMcp\Project\MacTheme;
use PHPUnit\Framework\TestCase;
use PDO;

final class ThemeInstallerTest extends TestCase
{
    private string $root;
    protected function setUp(): void
    {
        $this->root=sys_get_temp_dir().'/theme-test-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/source',0700,true);
        mkdir($this->root.'/target',0700,true);
        file_put_contents($this->root.'/source/bootstrap.min.css','body{color:red}');
        file_put_contents($this->root.'/target/custom.css','body{margin:0}');
    }
    protected function tearDown(): void
    {
        $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $f) {if($f->isDir()&&!$f->isLink())rmdir($f->getPathname());else unlink($f->getPathname());}
        rmdir($this->root);
    }
    public function testPhpThemeUsesManagedLinkWithoutRewritingTheSocle(): void
    {
        $target=$this->root.'/target';
        $sha=str_repeat('c',40);
        $header='<link rel="stylesheet" href="/devmcp-theme/current.css">';
        file_put_contents($target.'/top.php',$header);
        file_put_contents($target.'/index.php','<?php require __DIR__."/top.php";');
        $installer=new ThemeInstaller();
        $installer->install($this->root.'/source',$target,$sha,['bootstrap.min.css']);
        self::assertTrue($installer->activate($target,$sha)['page_linked']);
        self::assertStringContainsString($sha.'/bootstrap.min.css',file_get_contents($target.'/devmcp-theme/current.css'));
        self::assertSame($header,file_get_contents($target.'/top.php'));
    }

    public function testMacBuildLinksOnlyTheRequestedThemeOnce(): void
    {
        $root = realpath($this->root);
        $www = $root.'/target';
        $sha = str_repeat('a', 40);
        mkdir($root.'/.devmcp-themes');
        (new ThemeInstaller())->install($root.'/source', $root.'/.devmcp-themes', $sha, ['bootstrap.min.css']);
        file_put_contents($www.'/index.html', '<html><head></head><body></body></html>');
        file_put_contents($www.'/icon.png', 'original');
        MacTheme::apply($root, $sha, $www);
        MacTheme::apply($root, $sha, $www);
        self::assertSame(1, substr_count(file_get_contents($www.'/index.html'), 'devmcp-theme/current.css'));
        self::assertSame('original', file_get_contents($www.'/icon.png'));
        self::assertSame('body{margin:0}', file_get_contents($www.'/custom.css'));
        $this->expectException(\RuntimeException::class);
        MacTheme::apply($root, str_repeat('b', 40), $www);
    }

    public function testGeneratedDistributionSurvivesCordovaRegenerationIncludingIconAndFonts(): void
    {
        $root = realpath($this->root);
        $source = $root.'/source';
        $sha = str_repeat('c',40);
        $assets = ['bootstrap.min.css','assets/bootstrap.bundle.min.js','assets/fontawesome/css/all.min.css',
            'assets/fontawesome/webfonts/font.woff2','icon.png'];
        mkdir($source.'/assets/fontawesome/css',0700,true);
        mkdir($source.'/assets/fontawesome/webfonts',0700,true);
        foreach ($assets as $path) file_put_contents($source.'/'.$path,'generated-'.$path);
        file_put_contents($source.'/unrelated.js','not selected');
        $job = ['project_id'=>'sample','theme_id'=>'sample-theme','deployment_id'=>str_repeat('d',32),
            'package'=>ThemeInstaller::bundle($source,$assets,'sample','Cowprod/fixture',$sha)];
        $job = json_decode(json_encode($job,JSON_THROW_ON_ERROR),true,flags:JSON_THROW_ON_ERROR);
        $receipt = MacTheme::install($root,$job);
        self::assertSame($job['package']['distribution_sha256'],$receipt['distribution_sha256']);
        self::assertSame(5,$receipt['resource_count']);
        self::assertFalse(MacTheme::install($root,$job)['changed']);
        $copy = $root.'/target';
        mkdir($copy.'/public');
        mkdir($copy.'/www');
        file_put_contents($copy.'/www/index.html','placeholder');
        file_put_contents($copy.'/public/index.html','<head><link href="devmcp-theme/current.css"><link href="assets/fontawesome/css/all.min.css"></head><script src="js/bootstrap.bundle.min.js"></script>');
        $expected = MacTheme::prepare($root,$sha,$copy);
        $public = $copy.'/public';
        $assetsRoot = $public.'/devmcp-theme/'.$sha;
        foreach ($assets as $path) self::assertFileEquals($source.'/'.$path,$assetsRoot.'/'.$path);
        self::assertFileDoesNotExist($assetsRoot.'/unrelated.js');
        $html = file_get_contents($public.'/index.html');
        self::assertStringContainsString('devmcp-theme/'.$sha.'/assets/bootstrap.bundle.min.js',$html);
        self::assertStringContainsString('devmcp-theme/'.$sha.'/assets/fontawesome/css/all.min.css',$html);
        self::assertSame(1,substr_count($html,'bootstrap.bundle.min.js'));
        rename($public,$copy.'/prepared');
        MacTheme::verify($copy.'/prepared',$sha,$expected);
        file_put_contents($copy.'/prepared/devmcp-theme/current.css','stock');
        $this->expectExceptionMessage('replaced the selected theme');
        MacTheme::verify($copy.'/prepared',$sha,$expected);
    }

    public function testInvalidDistributionNeverBecomesAnInstallation(): void
    {
        $root = realpath($this->root);
        $sha = str_repeat('a',40);
        $package = ThemeInstaller::bundle($root.'/source',['bootstrap.min.css'],'demo','Cowprod/theme',$sha);
        $package['distribution_sha256'] = str_repeat('0',64);
        try {
            (new ThemeInstaller())->receive($package,$root.'/target');
            self::fail('Corrupt bundle accepted');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('checksum',$error->getMessage());
        }
        self::assertDirectoryDoesNotExist($root.'/target/devmcp-theme');
        $this->expectExceptionMessage('Missing resource: icon.png');
        ThemeInstaller::bundle($root.'/source',['bootstrap.min.css','icon.png'],'demo','Cowprod/theme',$sha);
    }

    public function testInstallUpdateAndIdempotence(): void
    {
        $i=new ThemeInstaller();
        $a=str_repeat('a',40);$b=str_repeat('b',40);
        $s=$this->root.'/source';$d=$this->root.'/target';
        $first=$i->install($s,$d,$a,['bootstrap.min.css']);
        self::assertTrue($first['changed']);
        self::assertFalse($i->install($s,$d,$a,['bootstrap.min.css'])['changed']);
        file_put_contents($s.'/bootstrap.min.css','body{color:blue}');
        self::assertTrue($i->install($s,$d,$b,['bootstrap.min.css'])['changed']);
        self::assertFileDoesNotExist($d.'/devmcp-theme/current.css');
        self::assertSame('body{color:red}', file_get_contents($d.'/devmcp-theme/'.$a.'/bootstrap.min.css'));
        self::assertSame('body{color:blue}', file_get_contents($d.'/devmcp-theme/'.$b.'/bootstrap.min.css'));
        self::assertSame('body{margin:0}',file_get_contents($d.'/custom.css'));
    }
    public function testFailedInstallDoesNotAdvanceSqlSha(): void
    {
        if(!in_array('sqlite',PDO::getAvailableDrivers(),true))self::markTestSkipped('SQLite required');
        $db=new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $db->exec("CREATE TABLE dm_theme(id TEXT PRIMARY KEY,name TEXT,project TEXT,repository TEXT,preview TEXT,is_default INT)");
        $db->exec("INSERT INTO dm_theme VALUES ('quartz','Quartz','theme-quartz','https://github.com/Cowprod/theme-quartz','',1)");
        $db->exec("CREATE TABLE dm_project_theme(project_id TEXT PRIMARY KEY,theme_id TEXT,installed_sha TEXT)");
        $db->exec("INSERT INTO dm_project_theme VALUES ('demo','quartz',NULL)");
        $c=new ThemeCatalogue($db);$i=new ThemeInstaller();$a=str_repeat('a',40);$b=str_repeat('b',40);
        $s=$this->root.'/source';$d=$this->root.'/target';
        $c->installLocal('demo','quartz',$a,fn()=>$i->install($s,$d,$a,['bootstrap.min.css']));
        try {
            $c->installLocal('demo','quartz',$b,fn()=>$i->install($s,$d,$b,['missing.css']));
            self::fail('Expected failure');
        }catch(\RuntimeException $e){self::assertSame($a,$c->assignment('demo')['installed_sha']);}
        self::assertDirectoryDoesNotExist($d.'/devmcp-theme/'.$b);
    }
    public function testRejectExecutableAssets(): void
    {
        file_put_contents($this->root.'/source/test.php','test');
        $this->expectException(\RuntimeException::class);
        (new ThemeInstaller())->install($this->root.'/source',$this->root.'/target',str_repeat('a',40),['test.php']);
    }

    public function testManagedStylesheetSwitchesWithoutChangingOtherPageContent(): void
    {
        $installer=new ThemeInstaller();
        $a=str_repeat('a',40);$b=str_repeat('b',40);
        $s=$this->root.'/source';$d=$this->root.'/target';
        $installer->install($s,$d,$a,['bootstrap.min.css']);
        $legacy = '<!doctype html><html><head><link rel="stylesheet" href="devmcp-theme/'.$a.'/bootstrap.min.css"></head><body><h1>#1</h1></body></html>';
        file_put_contents($d.'/index.html', $legacy);
        self::assertFalse($installer->activate($d, $a)['page_linked']);
        self::assertSame($legacy, file_get_contents($d.'/index.html'));

        $original = str_replace($a.'/bootstrap.min.css', 'current.css', $legacy);
        file_put_contents($d.'/index.html', $original);
        $initial=$installer->activate($d,$a);
        self::assertTrue($initial['page_linked']);
        self::assertFalse($initial['html_changed']);
        self::assertStringContainsString('devmcp-theme/current.css',file_get_contents($d.'/index.html'));
        self::assertStringContainsString($a.'/bootstrap.min.css',file_get_contents($d.'/devmcp-theme/current.css'));
        self::assertStringContainsString('<h1>#1</h1>',file_get_contents($d.'/index.html'));
        $savedHtml=file_get_contents($d.'/index.html');
        $savedCss=file_get_contents($d.'/devmcp-theme/current.css');
        file_put_contents($s.'/bootstrap.min.css','body{color:blue}');
        $installer->install($s,$d,$b,['bootstrap.min.css']);
        $next=$installer->activate($d,$b);
        self::assertSame('devmcp-theme/current.css',$next['entrypoint']);
        self::assertStringContainsString($b.'/bootstrap.min.css',file_get_contents($d.'/devmcp-theme/current.css'));
        self::assertStringContainsString('devmcp-theme/current.css',file_get_contents($d.'/index.html'));
        self::assertSame($original,file_get_contents($d.'/index.html'));
        ($next['rollback'])();
        self::assertSame($savedHtml,file_get_contents($d.'/index.html'));
        self::assertSame($savedCss,file_get_contents($d.'/devmcp-theme/current.css'));
        self::assertFalse($installer->activate($d,$a)['html_changed']);
    }
}
