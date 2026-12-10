<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Ai\Application\LlmGateway;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\Content\CmsRepository;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * Super-admin Showcase CMS API (`/admin/api/cms/*`):
 * manages Help Centre (`/aide`), Guides (`/guides`) and What's New (`/nouveautes`)
 * with rich SOP-Studio-grade Markdown editing, image uploads and AI drafting/rewriting.
 */
#[Route(path: '/cms/articles', method: RequestMethod::GET)]
#[Route(path: '/cms/articles', method: RequestMethod::POST)]
#[Route(path: '/cms/articles/reorder', method: RequestMethod::POST)]
#[Route(path: '/cms/articles/[uuid:id]', method: RequestMethod::GET)]
#[Route(path: '/cms/articles/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/cms/articles/[uuid:id]', method: RequestMethod::DELETE)]
#[Route(path: '/cms/articles/[uuid:id]/assist', method: RequestMethod::POST)]
#[Route(path: '/cms/upload', method: RequestMethod::POST)]
class CmsApi extends AdminApi implements RequestHandlerInterface
{
    private const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
    private const ALLOWED_IMAGE_MIMES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    private const INLINE_ACTIONS = [
        'improve' => 'Améliore la clarté, la précision éditoriale et la fluidité de ce passage sans changer le sens.',
        'longer' => 'Développe et enrichis ce passage avec des explications concrètes et actionnables pour un lecteur DemoBox.',
        'shorter' => 'Raccourcis ce passage en gardant uniquement les informations essentielles.',
        'fix' => 'Corrige uniquement l’orthographe, la grammaire et la ponctuation sans reformuler le style.',
        'simplify' => 'Simplifie ce passage pour qu’un nouvel utilisateur le comprenne immédiatement.',
        'continue' => 'Écris la suite logique et fluide de ce passage en un ou deux paragraphes.',
        'translate' => 'Traduis fidèlement ce passage en :language.',
        'custom' => ':instruction',
    ];

    public function __construct(
        private CmsRepository $cms,
        private LlmGateway $llm,
        private SecurityAuditTrail $audit,
        #[Inject('config.dirs.webroot')]
        private string $webroot,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        $id = $request->getAttribute('id');
        /** @var UserEntity $admin */
        $admin = $request->getAttribute(UserEntity::class);

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/cms/upload')) {
            return $this->handleUpload($request, $admin);
        }

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/cms/articles/reorder')) {
            $body = (array) $request->getParsedBody();
            $section = (string) ($body['section'] ?? '');
            $ids = is_array($body['ids'] ?? null) ? array_values($body['ids']) : [];
            try {
                $this->cms->reorder($section, $ids);
            } catch (InvalidArgumentException $e) {
                throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_cms_input');
            }

            return new JsonResponse(['ok' => true], headers: ['Cache-Control' => 'no-store']);
        }

        if ($id === null) {
            if ($method === RequestMethod::GET->value) {
                $q = $request->getQueryParams();
                $result = $this->cms->listAdmin(
                    is_string($q['section'] ?? null) && $q['section'] !== '' && $q['section'] !== 'all' ? $q['section'] : null,
                    is_string($q['status'] ?? null) && $q['status'] !== '' && $q['status'] !== 'all' ? $q['status'] : null,
                    is_string($q['q'] ?? null) ? $q['q'] : null,
                );

                return new JsonResponse($result, headers: ['Cache-Control' => 'no-store']);
            }

            if ($method === RequestMethod::POST->value) {
                $body = (array) $request->getParsedBody();
                try {
                    $article = $this->cms->create($body);
                } catch (InvalidArgumentException $e) {
                    throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY);
                }
                $this->audit->recordBestEffort('cms.article.created', 'success', 'admin', (string) $admin->getId(), 'cms_article', (string) ($article['id'] ?? ''));

                return new JsonResponse(['data' => $article], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
            }
        }

        $articleId = (string) $id;

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/assist')) {
            return $this->handleAssist($request, $articleId);
        }

        if ($method === RequestMethod::GET->value) {
            $article = $this->cms->findById($articleId);
            if ($article === null) {
                throw new NotFoundException();
            }

            return new JsonResponse(['data' => $article], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::PATCH->value) {
            $body = (array) $request->getParsedBody();
            try {
                $updated = $this->cms->update($articleId, $body);
            } catch (InvalidArgumentException $e) {
                throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_cms_input');
            }
            if ($updated === null) {
                throw new NotFoundException();
            }
            $this->audit->recordBestEffort('cms.article.updated', 'success', 'admin', (string) $admin->getId(), 'cms_article', $articleId);

            return new JsonResponse(['data' => $updated], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::DELETE->value) {
            if (!$this->cms->delete($articleId)) {
                throw new NotFoundException();
            }
            $this->audit->recordBestEffort('cms.article.deleted', 'success', 'admin', (string) $admin->getId(), 'cms_article', $articleId);

            return new JsonResponse(['ok' => true], headers: ['Cache-Control' => 'no-store']);
        }

        throw new NotFoundException();
    }

    private function handleUpload(ServerRequestInterface $request, UserEntity $admin): ResponseInterface
    {
        $files = $request->getUploadedFiles();
        $file = $files['file'] ?? $files['image'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            throw new HttpException(message: 'Aucune image valide reçue.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_cms_image');
        }
        $size = (int) ($file->getSize() ?? 0);
        if ($size <= 0 || $size > self::MAX_IMAGE_BYTES) {
            throw new HttpException(message: 'L’image doit faire moins de 5 Mo.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_cms_image');
        }
        $bytes = (string) $file->getStream();
        if ($bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw new HttpException(message: 'L’image doit faire moins de 5 Mo.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_cms_image');
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->buffer($bytes);
        $ext = self::ALLOWED_IMAGE_MIMES[$mime] ?? null;
        if ($ext === null) {
            throw new HttpException(message: 'Formats acceptés : PNG, JPEG, WebP ou GIF.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_cms_image');
        }

        $dir = rtrim($this->webroot, '/\\') . '/uploads/cms';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new HttpException(message: 'Impossible de créer le dossier de stockage des images CMS.', statusCode: StatusCode::INTERNAL_SERVER_ERROR, errorCode: 'cms_upload_failed');
        }
        $filename = bin2hex(random_bytes(16)) . '.' . $ext;
        if (file_put_contents($dir . '/' . $filename, $bytes) === false) {
            throw new HttpException(message: 'Échec de l’écriture du fichier image.', statusCode: StatusCode::INTERNAL_SERVER_ERROR, errorCode: 'cms_upload_failed');
        }

        $url = '/uploads/cms/' . $filename;
        $this->audit->recordBestEffort('cms.image.uploaded', 'success', 'admin', (string) $admin->getId(), 'cms_upload', $filename);

        return new JsonResponse(['url' => $url], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
    }

    private function handleAssist(ServerRequestInterface $request, string $articleId): ResponseInterface
    {
        $article = $this->cms->findById($articleId);
        if ($article === null) {
            throw new NotFoundException();
        }
        $body = (array) $request->getParsedBody();
        $mode = (string) ($body['mode'] ?? 'document');

        $sectionLabels = [
            'aide' => "Centre d'aide (tutoriel pas à pas clair et actionnable)",
            'guides' => 'Guide pratique B2B (méthode, bonnes pratiques, exemples concrets)',
            'nouveautes' => 'Note de version / Nouveauté produit (concise, orientée bénéfices)',
        ];
        $sectionDesc = $sectionLabels[$article['section']] ?? 'Article éditorial';

        if ($mode === 'selection') {
            $action = (string) ($body['action'] ?? 'improve');
            $selection = mb_substr(trim((string) ($body['selection'] ?? '')), 0, 20000);
            $instruction = mb_substr(trim((string) ($body['instruction'] ?? '')), 0, 1000);
            $language = mb_substr(trim((string) ($body['language'] ?? 'français')), 0, 40);
            if ($selection === '') {
                throw new HttpException(message: 'Sélectionnez un passage à retravailler.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_cms_input');
            }
            $rule = self::INLINE_ACTIONS[$action] ?? self::INLINE_ACTIONS['improve'];
            $rule = str_replace([':instruction', ':language'], [$instruction ?: 'Améliore ce passage.', $language], $rule);
            $system = "Tu es rédacteur technique senior pour DemoBox (plateforme B2B de formation, tutoriels filmés, SOP, Agents Live et Copilote IA).\n"
                . "Contexte : {$sectionDesc} — « {$article['title']} ».\n"
                . "Ne mentionne jamais de fournisseurs d’IA internes ou de noms de modèles externes : parle uniquement de DemoBox et de son agent IA.\n"
                . "Renvoie UNIQUEMENT le passage réécrit en Markdown propre, sans préambule, sans balise ```markdown, sans commentaire.";
            $prompt = "Consigne : {$rule}\n\nPassage sélectionné :\n{$selection}";
            $role = LlmGateway::ROLE_FAST;
            $maxTokens = 3000;
        } else {
            $instruction = mb_substr(trim((string) ($body['instruction'] ?? '')), 0, 2000);
            if ($instruction === '') {
                throw new HttpException(message: 'Indiquez ce que vous souhaitez rédiger ou améliorer.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_cms_input');
            }
            $currentTitle = mb_substr(trim((string) ($body['title'] ?? $article['title'])), 0, 240);
            $currentDesc = mb_substr(trim((string) ($body['description'] ?? $article['description'])), 0, 500);
            $currentContent = mb_substr((string) ($body['content'] ?? $article['content']), 0, 30000);

            $system = "Tu es rédacteur en chef et architecte documentation de DemoBox (plateforme B2B de formation logiciel, capture vidéo & cloud, guides interactifs, SOP Studio, Agents Live, Copilote IA et certificats).\n"
                . "Tu écris en français professionnel, clair, structuré et moderne (style documentation Stripe / Linear / Notion).\n"
                . "Section cible : {$sectionDesc}.\n"
                . "Règles :\n"
                . "- Renvoie UNIQUEMENT le contenu Markdown complet de l'article (commence directement par le premier paragraphe ou sous-titre ##, ne répète pas le titre principal H1).\n"
                . "- Utilise des titres ## / ###, listes numérotées pour les étapes, citations > pour les conseils/avertissements, tableaux ou schémas ```mermaid si pertinents.\n"
                . "- Préserve les images existantes `![...](/uploads/cms/...)` si présentes.\n"
                . "- Ne mentionne jamais de fournisseurs d'IA internes (pas de noms de LLM externes) ; parle toujours de DemoBox et de son agent IA.";
            $prompt = "Titre de l'article : {$currentTitle}\n"
                . "Extrait / résumé : " . ($currentDesc ?: '(non défini)') . "\n\n"
                . "Consigne du rédacteur : {$instruction}\n\n"
                . ($currentContent !== '' ? "Contenu actuel de l'article :\n---\n{$currentContent}\n---" : "L'article est actuellement vide : rédige une première version complète et prête à publier.");
            $role = LlmGateway::ROLE_PRIMARY;
            $maxTokens = 4500;
        }

        try {
            $res = $this->llm->complete(
                [['role' => 'user', 'content' => $prompt]],
                [
                    'workspace' => null,
                    'role' => $role,
                    'system' => $system,
                    'max_tokens' => $maxTokens,
                    'thinking' => ['type' => 'disabled'],
                ],
            );
        } catch (Throwable) {
            throw new HttpException(
                message: 'L’assistant IA est momentanément indisponible. Vérifiez vos clés dans Paramètres → Claude / OpenRouter.',
                statusCode: StatusCode::SERVICE_UNAVAILABLE,
                errorCode: 'cms_ai_unavailable',
            );
        }

        $text = trim((string) ($res['text'] ?? ''));
        if ($text === '') {
            throw new HttpException(message: 'L’assistant IA n’a renvoyé aucun contenu.', statusCode: StatusCode::BAD_GATEWAY, errorCode: 'cms_ai_unavailable');
        }

        return new JsonResponse(['text' => $text], headers: ['Cache-Control' => 'no-store']);
    }
}
