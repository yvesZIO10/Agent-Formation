<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Psr\Http\Message\ResponseInterface;
use User\Domain\Entities\UserEntity;

/**
 * Lot 5, D : le logo de l'entreprise, sur ses guides et l'écran de titre de
 * ses tutos. Ceux qui gèrent l'entreprise le posent ; ses membres le voient ;
 * une autre entreprise ne le trouve pas. Rien d'autre qu'une petite image.
 */
final class CompanyLogoTest extends AgentTestCase
{
    public function testTheLogoIsDrawnAgainAndReduced(): void
    {
        $response = $this->send(self::image('png', 1600, 400));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $url = $this->json($response)['logo_url'];
        self::assertStringStartsWith("/api/workspaces/{$this->c->id()}/logo?v=", $url);

        $logo = $this->request('GET', $url, $this->c->learner);
        self::assertSame(200, $logo->getStatusCode(), 'every member sees it');
        self::assertSame('image/png', $logo->getHeaderLine('Content-Type'));
        $size = getimagesizefromstring((string) $logo->getBody());
        self::assertSame([800, 200], [$size[0] ?? 0, $size[1] ?? 0], 'never larger than 800 x 400');

        $company = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}", $this->c->owner));
        self::assertSame($url, $company['logo_url'] ?? null, 'the company says where its logo is');

        self::assertSame(200, $this->send(self::image('jpeg', 300, 300))->getStatusCode(), 'a JPEG too');
        $again = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}", $this->c->owner));
        self::assertNotSame($url, $again['logo_url'], 'a new version: no cache keeps the old one');
    }

    public function testOnlyASmallPngOrJpeg(): void
    {
        foreach ([
            'gif' => self::image('gif', 50, 50),
            'svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            'php' => "<?php echo 'non';",
            'trop lourd' => str_repeat('A', 1024 * 1024 + 1),
        ] as $what => $bytes) {
            self::assertSame(400, $this->send($bytes)->getStatusCode(), $what);
        }
        self::assertSame(400, $this->request('POST', "/api/workspaces/{$this->c->id()}/logo", $this->c->owner)->getStatusCode(), 'no file');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$this->c->id()}/logo", $this->c->owner)->getStatusCode(), 'none set');
    }

    public function testThoseWhoManageTheCompanySetIt(): void
    {
        self::assertNotSame(200, $this->send(self::image('png', 100, 50), $this->c->creator)->getStatusCode(), 'a creator does not');
        self::assertNotSame(200, $this->send(self::image('png', 100, 50), $this->c->learner)->getStatusCode(), 'a learner does not');
        self::assertSame(200, $this->send(self::image('png', 100, 50), $this->c->admin)->getStatusCode());

        self::assertSame(204, $this->request('DELETE', "/api/workspaces/{$this->c->id()}/logo", $this->c->admin)->getStatusCode());
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$this->c->id()}/logo", $this->c->owner)->getStatusCode(), 'removed');
    }

    public function testAnotherCompanyFindsNoLogo(): void
    {
        $this->send(self::image('png', 100, 50));
        $other = $this->company('autre');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$this->c->id()}/logo", $other->owner)->getStatusCode());
        self::assertSame(404, $this->send(self::image('png', 100, 50), $other->owner)->getStatusCode());
        self::assertSame(404, $this->request('DELETE', "/api/workspaces/{$this->c->id()}/logo", $other->owner)->getStatusCode());
        self::assertSame(200, $this->request('GET', "/api/workspaces/{$this->c->id()}/logo", $this->c->owner)->getStatusCode(), 'still there');
    }

    private function send(string $bytes, ?UserEntity $user = null): ResponseInterface
    {
        $file = new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'logo');

        return $this->request('POST', "/api/workspaces/{$this->c->id()}/logo", $user ?? $this->c->owner, [], [], ['logo' => $file]);
    }

    public static function image(string $type, int $w, int $h): string
    {
        $image = imagecreatetruecolor($w, $h);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 30, 30));
        ob_start();
        match ($type) {
            'png' => imagepng($image),
            'jpeg' => imagejpeg($image),
            'gif' => imagegif($image),
        };

        return (string) ob_get_clean();
    }
}
