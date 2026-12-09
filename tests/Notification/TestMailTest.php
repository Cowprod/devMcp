<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\Tests\Notification;

use Cowprod\DevMcp\Artifact\ArtifactService;
use Cowprod\DevMcp\Audit\AuditLogger;
use Cowprod\DevMcp\Execution\{ActionRunner, FileJobStore, JobManager};
use Cowprod\DevMcp\Mcp\ProjectTools;
use Cowprod\DevMcp\Notification\{SmtpJobMail, TestMail};
use Cowprod\DevMcp\Project\ProjectRegistry;
use Cowprod\DevMcp\Tests\Support\McpWireClient;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TestMailTest extends TestCase
{
    public function testMimePreservesHtmlAndEncodesAccentedSubject(): void
    {
        $mail = new SmtpJobMail('sender@example.org', 'fake-password', 'test@example.org');
        $html = '<p style="color:#7545F5;">Livraison confirmée</p>';
        $plain = TestMail::plainText($html);
        [$id, $wire] = $mail->composeAlternative('Livraison confirmée', $plain, $html);
        self::assertSame('Livraison confirmée', $plain);
        self::assertMatchesRegularExpression('/^<devmcp\.test\.[a-f0-9]{32}@example\.org>$/D', $id);
        preg_match('/^Subject: (.+)\r$/m', $wire, $subject);
        self::assertSame('Livraison confirmée', mb_decode_mimeheader($subject[1]));
        self::assertStringContainsString('Content-Type: multipart/alternative;', $wire);
        self::assertStringContainsString("text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)), $wire);
        self::assertStringContainsString("text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($plain)), $wire);
        self::assertStringNotContainsString('fake-password', $wire);
    }

    public function testRejectsHeaderInjection(): void
    {
        $this->expectException(RuntimeException::class);
        TestMail::validateSubject("Design\r\nBcc: other@example.org");
    }

    public function testLimitedWorkspaceReadRejectsSymlinkAndOversize(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/mail-test-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        try {
            file_put_contents("$root/gallery.html", '<p>Bonjour</p>');
            file_put_contents("$root/large.html", str_repeat('x', TestMail::BODY_BYTES + 1));
            symlink('/etc/hosts', "$root/outside.html");
            self::assertSame('<p>Bonjour</p>', TestMail::read($root, 'gallery.html'));
            foreach (['outside.html', 'large.html', '../hosts'] as $path) {
                try {
                    TestMail::read($root, $path);
                    self::fail('Unsafe mail source accepted');
                } catch (\InvalidArgumentException|RuntimeException) {
                    self::assertTrue(true);
                }
            }
        } finally {
            foreach (glob("$root/*") as $file) {
                unlink($file);
            }
            rmdir($root);
        }
    }

    public function testCatalogueAndJobQueueThroughMcp(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/mail-mcp-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        try {
            $projects = ProjectRegistry::fromConfig(['projects' => ['sample' => ['root' => $root]]]);
            $audit = new AuditLogger($root . '/audit.log');
            $store = new FileJobStore($root . '/jobs');
            $jobs = new JobManager($projects, $store, new ArtifactService(), $audit);
            $tools = new ProjectTools($projects, new ActionRunner($audit), $jobs, $audit, testMailEnabled: true);
            self::assertContains('mail.test', array_column($tools->actionList('sample')['actions'], 'id'));
            $description = $tools->actionDescribe('sample', 'mail.test');
            self::assertFalse(array_column($description['parameters'], 'required', 'id')['text_path']);
            $wire = McpWireClient::call($tools, 'action_start', [
                'project' => 'sample', 'action' => 'mail.test',
                'arguments' => ['recipient' => 'test@example.org', 'subject' => 'Galerie', 'html_path' => 'public/gallery.html'],
            ]);
            self::assertFalse($wire['result']['isError'] ?? false);
            $result = $wire['result']['structuredContent'] ?? json_decode($wire['result']['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('queued', $store->get($result['job_id'])->status);
        } finally {
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }
}
