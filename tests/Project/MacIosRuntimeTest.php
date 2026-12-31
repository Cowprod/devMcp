<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Tests\Project;
use Cowprod\DevMcp\Project\MacIosRuntime;
use Cowprod\DevMcp\Project\MacProjectRuntime;
use PHPUnit\Framework\TestCase;
use RuntimeException;
final class MacIosRuntimeTest extends TestCase
{
    public function testRequiresAnExplicitDestinationAndDoesNotFallBackFromDeviceToSimulator(): void
    {
        MacIosRuntime::arguments(['target'=>'simulator']);
        MacIosRuntime::arguments(['target'=>'device','team_id'=>'FB3A74YU84','method'=>'debugging']);
        self::expectException(RuntimeException::class);
        MacIosRuntime::arguments(['team_id'=>'FB3A74YU84']);
    }
    public static function invalidBuilds(): array
    {
        return [[['target'=>'simulator','method'=>'debugging']],[['target'=>'device','team_id'=>'bad']],
            [['target'=>'device','pin'=>'not-a-build-option']],[['target'=>'device','method'=>'app-store-connect']],[['target'=>'device','command'=>'whoami']]];
    }
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidBuilds')]
    public function testRejectsInvalidBuildArguments(array $args): void
    {
        self::expectException(RuntimeException::class);MacIosRuntime::arguments($args);
    }
    public function testAcceptsAnExplicitWorkspaceAndScheme(): void
    {
        $config=MacIosRuntime::configuration(['kind'=>'workspace','path'=>'native/App.xcworkspace','scheme'=>'App','configuration'=>'Release']);
        self::assertSame('native/App.xcworkspace',$config['path']);self::assertNull($config['team_id']);
    }
    public function testExportUsesAppleRsyncBeforeHomebrewWithoutChangingOtherEnvironment(): void
    {
        $method=new \ReflectionMethod(MacIosRuntime::class,'exportEnvironment');
        $env=$method->invoke(null,['PATH'=>'/opt/homebrew/bin:/usr/local/bin:/usr/bin','LANG'=>'en_US.UTF-8']);
        self::assertStringStartsWith('/usr/bin:/bin:/usr/sbin:/sbin:', $env['PATH']);
        self::assertStringContainsString('/opt/homebrew/bin', $env['PATH']);
        self::assertSame('en_US.UTF-8',$env['LANG']);
    }
    public function testRejectsContainerTraversal(): void
    {
        self::expectException(\InvalidArgumentException::class);
        MacIosRuntime::configuration(['kind'=>'project','path'=>'../Other.xcodeproj','scheme'=>'App','configuration'=>'Release']);
    }

    public function testOnePostPerStageAndNoMachinePingDuringCommandStartup(): void
    {
        $sent=[];
        $post=static function(string $endpoint,array $body)use(&$sent){
            self::assertSame('/v1/agent/job-result',$endpoint);
            self::assertSame('ios-heartbeat',$body['queue']);
            self::assertTrue($body['result']['running']);
            $sent[]=$body['result']['stage'];
            return ['ok'=>true];
        };
        $property=new \ReflectionProperty(MacIosRuntime::class,'heartbeat');
        $previous=$property->getValue();
        $stage=new \ReflectionProperty(MacIosRuntime::class,'buildStage');
        $before=$stage->getValue();
        $log=tempnam(sys_get_temp_dir(),'heartbeat-');
        try {
            $property->setValue(null,static fn($progress)=>MacProjectRuntime::mobileHeartbeat(
                $post,str_repeat('a',32),'ios_build',$progress));
            $command=new \ReflectionMethod(MacIosRuntime::class,'command');
            // No Cordova, Xcode or application. A short-lived PHP process exercises the progress loop.
            $command->invoke(null,[PHP_BINARY,'-r','usleep(30000);','--','prepare','ios'],__DIR__,$log);
            self::assertSame(['preparing-cordova-platform'],$sent);
        } finally {
            $property->setValue(null,$previous);
            $stage->setValue(null,$before);
            unlink($log);
        }
    }

    public function testRetryOnlyTransientProgressAndNeverRepeatCommands(): void
    {
        $calls=[];$sleep=[];
        $post=static function($url,$body)use(&$calls){
            $calls[]=[$url,$body];
            if (count($calls)<3) throw new RuntimeException('Transient HTTP response',count($calls)===1?503:429);
            return ['ok'=>true];
        };
        MacProjectRuntime::mobileHeartbeat($post,str_repeat('b',32),'android_build',['stage'=>'prepare'],
            static function($delay)use(&$sleep){$sleep[]=$delay;});
        self::assertSame([2,4],$sleep);
        self::assertSame('mobile-heartbeat',$calls[0][1]['queue']);
        self::assertSame([$calls[0],$calls[0],$calls[0]],$calls);
    }

    public function testLeaseRejectionAndPersistentFailuresStayVisible(): void
    {
        foreach ([400=>1,403=>1,503=>3,-28=>3] as $code=>$expected) {
            $calls=0;
            try {
                MacProjectRuntime::mobileHeartbeat(static function()use(&$calls,$code){
                    ++$calls;
                    throw new RuntimeException('Central POST /v1/agent/job-result failed',$code);
                },str_repeat('c',32),'ios_build',['stage'=>'preparing-cordova-platform'],static fn()=>null);
                self::fail('Heartbeat failure ignored');
            } catch (RuntimeException $error) {
                self::assertSame($expected,$calls);
                self::assertStringContainsString('preparing-cordova-platform',$error->getMessage());
                self::assertStringContainsString('/v1/agent/job-result',$error->getMessage());
            }
        }
    }
}
