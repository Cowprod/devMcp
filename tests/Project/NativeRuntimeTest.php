<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Tests\Project;

use Cowprod\DevMcp\Project\NativeActions;
use Cowprod\DevMcp\Project\NativeRuntime;
use PHPUnit\Framework\TestCase;

final class NativeRuntimeTest extends TestCase
{
    public function testLostAcknowledgementUsesOneAttemptAndRetainsFailureReceipt(): void
    {
        $path=sys_get_temp_dir().'/delivery-'.bin2hex(random_bytes(10));
        $job=['id'=>bin2hex(random_bytes(16))];
        $attempts=[];
        $post=static function($url,$body)use(&$attempts){
            $attempts[]=$body['attempt'];
            return null;
        };
        try {
            \Cowprod\DevMcp\Project\ProjectDelivery::accept($job,$post,$path);
            self::fail('Unacknowledged offer executed');
        } catch (\RuntimeException $error) {
            self::assertCount(2,$attempts);
            self::assertSame($attempts[0],$attempts[1]);
            $receipt=json_decode(file_get_contents($path),true);
            self::assertSame($attempts[0],$receipt['result']['delivery_failed']);
        } finally {
            if (is_file($path)) unlink($path);
        }
    }

    public function testOptionsAreValidatedBeforeEnqueue(): void
    {
        foreach ([['manifest_path'=>'../Cargo.toml'],['manifest_path'=>'/tmp/Cargo.toml'],['package'=>'--help'],
            ['target'=>'a/b'],['timeout'=>0],['args'=>[null]],['args'=>["\0"]],['profile'=>'fast'],['workspace'=>true]] as $options) {
            try {
                NativeActions::validate('rust.run',$options);
                self::fail('Unsafe options accepted');
            } catch (\InvalidArgumentException $expected) {
                self::assertNotEmpty($expected->getMessage());
            }
        }
        self::assertSame([';echo test'],NativeActions::validate('rust.run',['args'=>[';echo test']])['args']);
        $this->expectException(\InvalidArgumentException::class);
        NativeActions::validate('rust.test',['workspace'=>true,'package'=>'foo']);
    }

    public function testNativeWorkspaceAndArtifactRoundTrip(): void
    {
        if (!function_exists('posix_geteuid') || !posix_geteuid() || !function_exists('pcntl_exec'))
            self::markTestSkipped('Non-root POSIX PHP CLI required');
        $root=realpath(sys_get_temp_dir()).'/native-test-'.bin2hex(random_bytes(6));
        mkdir($root,0700);
        try {
            $deployment=bin2hex(random_bytes(16));
            $run=static fn($action,$arguments=[])=>NativeRuntime::run(['id'=>bin2hex(random_bytes(16)),
                'deployment_id'=>$deployment,'action'=>$action,'arguments'=>$arguments],$root.'/src',$root.'/cache');
            $caps=$run('rust.capabilities');
            if (!$caps['cargo'] || !$caps['rustc']) self::markTestSkipped('Native Rust toolchain required');
            mkdir($root.'/src/app/src',0700,true);
            file_put_contents($root.'/src/Cargo.toml',"[workspace]\nmembers=[\"app\"]\nresolver=\"2\"\n");
            file_put_contents($root.'/src/app/Cargo.toml',"[package]\nname=\"demo\"\nversion=\"1.0.0\"\nedition=\"2021\"\n");
            file_put_contents($root.'/src/app/src/main.rs','fn main(){if std::env::args().nth(1).as_deref()==Some("wait"){std::thread::sleep(std::time::Duration::from_secs(8));}println!("{}",std::env::args().nth(1).unwrap());eprintln!("err");std::process::exit(7);} #[test] fn math(){assert_eq!(1+1,2);}');
            self::assertSame(0,$run('rust.check',['workspace'=>true])['exit_code']);
            self::assertSame(0,$run('rust.test',['package'=>'demo'])['exit_code']);
            $id=bin2hex(random_bytes(16));
            $build=NativeRuntime::run(['id'=>$id,'deployment_id'=>$deployment,'action'=>'rust.build','arguments'=>['profile'=>'release']],$root.'/src',$root.'/cache');
            self::assertSame(0,$build['exit_code'],$build['stderr']);
            $file=array_column($build['artifacts'],null,'name')['demo'];
            $chunk=$run('artifact',['job'=>$id,'offset'=>0,'length'=>256]+$file);
            self::assertSame(256,strlen(base64_decode($chunk['data'])));
            $runResult=$run('rust.run',['manifest_path'=>'app/Cargo.toml','bin'=>'demo','args'=>[';echo test']]);
            self::assertSame(7,$runResult['exit_code']);
            self::assertSame(";echo test\n",$runResult['stdout']);
            self::assertSame("err\n",$runResult['stderr']);
            $slow=$run('rust.run',['args'=>['wait'],'timeout'=>1]);
            self::assertTrue($slow['timed_out']);
            self::assertSame(124,$slow['exit_code']);
            self::assertFileDoesNotExist($root.'/src/Cargo.lock');
        } finally {
            $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $file) {
                if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
                else unlink($file->getPathname());
            }
            rmdir($root);
        }
    }
}
