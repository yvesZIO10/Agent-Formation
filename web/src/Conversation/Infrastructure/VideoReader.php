<?php

declare(strict_types=1);

namespace Conversation\Infrastructure;

use Billing\Application\Services\CreditMeter;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;

/**
 * Watches a video with the video reading model the super-admin chose (back office, OpenRouter): image and sound,
 * not only the words. ffmpeg measures first (duration, size, cuts between shots) and the model writes on those
 * measures, so the times of its reference sheet are real ones. The sheet is what the chat and the film studio read.
 */
class VideoReader
{
    /** ffmpeg on a long video, then the model watching it. */
    private const SECONDS = 420;
    /** What is sent once lightened: past it, the video is too long to be watched in one go. */
    private const MAX_SENT_BYTES = 45 * 1024 * 1024;
    private const MAX_CUTS = 200;

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[Inject('option.openrouter.api_key')]
        private ?string $key = null,
        #[Inject('option.openrouter.video_reading_model')]
        private ?string $model = null,
        #[Inject('option.whisper.ffmpeg')]
        private ?string $ffmpeg = null,
        private ?CreditMeter $meter = null,
        private string $url = 'https://openrouter.ai/api',
    ) {
    }

    public function isConfigured(): bool
    {
        return trim((string) $this->key) !== '' && trim((string) $this->model) !== '';
    }

    /** The reference sheet of a video, in Markdown. $transcript: what Whisper heard, may be empty. */
    public function read(string $path, string $transcript): string
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('Aucun modèle de lecture vidéo n\'est réglé.');
        }
        $facts = $this->measure($path);
        $light = tempnam(sys_get_temp_dir(), 'video') . '.mp4';
        try {
            // 720p at most, 10 images a second, the sound kept: what the model samples, at a few MB a minute.
            $this->run([
                $this->ffmpeg(), '-nostdin', '-loglevel', 'error', '-y', '-i', $path,
                '-vf', "scale=-2:'min(720,ih)'", '-r', '10', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '30',
                '-c:a', 'aac', '-b:a', '64k', '-ac', '1', '-movflags', '+faststart', $light,
            ]);
            $size = (int) @filesize($light);
            if ($size <= 0) {
                throw new RuntimeException('La vidéo n\'a pas pu être préparée.');
            }
            if ($size > self::MAX_SENT_BYTES) {
                throw new RuntimeException('La vidéo est trop longue pour être regardée d\'un coup : coupe-la en parties.');
            }

            return $this->ask(self::prompt($facts, $transcript), base64_encode((string) file_get_contents($light)));
        } finally {
            @unlink($light);
            @unlink(substr($light, 0, -4));
        }
    }

    /** @param array{duration:?float,size:?string,cuts:list<float>} $facts */
    public static function prompt(array $facts, string $transcript): string
    {
        $cuts = $facts['cuts'] === [] ? 'aucune coupe nette (un seul plan, ou des fondus)' : implode(', ', array_map(self::time(...), $facts['cuts']));
        $measures = sprintf(
            "Durée : %s. Image : %s. Coupes entre les plans, aux temps : %s.",
            $facts['duration'] === null ? 'inconnue' : self::time($facts['duration']),
            $facts['size'] ?? 'inconnue',
            $cuts,
        );
        $heard = trim($transcript) === '' ? '(rien, ou pas de transcription)' : mb_substr(trim($transcript), 0, 60_000);

        return <<<TXT
            Regarde et écoute toute la vidéo jointe, puis écris sa fiche de référence. Un autre modèle et un atelier de films
            vont travailler à partir de cette seule fiche, sans voir la vidéo : elle doit tout dire, exactement, sans rien inventer.
            Ce qui ne se voit pas ou ne s'entend pas n'y figure pas ; ce qui est incertain est marqué « (incertain) ».

            Mesures exactes faites avant toi par ffmpeg, à respecter : {$measures}
            Ce que la transcription automatique a entendu (sans les temps, peut contenir des erreurs) : {$heard}

            Écris en français, en Markdown, ces sections dans cet ordre, les temps en m:ss.d :
            ## Résumé — le sujet, le public, l'intention, en trois phrases.
            ## Plans — un tableau : | # | Début | Fin | Cadrage | Mouvement de caméra | Ce qu'on voit | Texte à l'écran (mot pour mot) | Transition vers le suivant |. Un plan par intervalle entre deux coupes mesurées ; scinde un plan si un changement net a échappé à la mesure, n'en fusionne jamais.
            ## Paroles — chaque phrase dite, mot pour mot, avec son temps et qui parle (voix off, personne à l'écran).
            ## Son — la musique (genre, tempo approximatif en BPM, changements et moments forts, avec leurs temps), les bruitages, les silences.
            ## Style visuel — la palette (codes hexadécimaux), la lumière, la typographie (famille ressemblante, graisse, taille relative, couleur, place, animation des textes), les graphismes, les logos, le format.
            ## Rythme et montage — la durée moyenne des plans, les accélérations, les raccords, les effets.
            ## Structure — l'accroche, le développement, l'appel à l'action, avec leurs temps.
            ## Pour s'en inspirer — 5 à 10 consignes concrètes pour refaire une vidéo dans ce style, sur un autre sujet.
            Ne nomme aucun outil ni aucune entreprise qui aurait servi à analyser la vidéo.
            TXT;
    }

    public static function time(float $seconds): string
    {
        return sprintf('%d:%04.1f', intdiv((int) $seconds, 60), fmod($seconds, 60.0));
    }

    /**
     * What ffmpeg measures in one pass: the duration, the size of the image, the cuts between shots.
     *
     * @return array{duration:?float,size:?string,cuts:list<float>}
     */
    private function measure(string $path): array
    {
        $log = $this->run([
            $this->ffmpeg(), '-nostdin', '-hide_banner', '-i', $path,
            '-vf', "select='gt(scene,0.3)',showinfo", '-an', '-f', 'null', '-',
        ]);

        return self::facts($log);
    }

    /** @return array{duration:?float,size:?string,cuts:list<float>} */
    public static function facts(string $log): array
    {
        $duration = preg_match('/Duration: (\d+):(\d\d):(\d\d(?:\.\d+)?)/', $log, $d) === 1
            ? (int) $d[1] * 3600 + (int) $d[2] * 60 + (float) $d[3]
            : null;
        $size = preg_match('/Stream #\S+.*Video:.*?(\d{2,5}x\d{2,5})/', $log, $s) === 1 ? $s[1] : null;
        preg_match_all('/\[Parsed_showinfo[^\]]*\].*?pts_time:\s*([\d.]+)/', $log, $c);
        $cuts = array_slice(array_values(array_unique(array_map(static fn(string $t): float => round((float) $t, 1), $c[1]))), 0, self::MAX_CUTS);

        return ['duration' => $duration, 'size' => $size, 'cuts' => $cuts];
    }

    private function ask(string $prompt, string $video): string
    {
        $model = trim((string) $this->model);
        $payload = json_encode([
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => $prompt],
                ['type' => 'video_url', 'video_url' => ['url' => 'data:video/mp4;base64,' . $video]],
            ]]],
            // Only the providers that neither keep nor train on what is sent, as everywhere else.
            'provider' => ['data_collection' => 'deny'],
            'usage' => ['include' => true],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $request = $this->requests->createRequest('POST', $this->url . '/v1/chat/completions')
            ->withHeader('Authorization', 'Bearer ' . trim((string) $this->key))
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streams->createStream($payload));
        $response = $this->http->withHttpsOnly()
            ->withMaxBytes(4 * 1024 * 1024)
            ->withMaxDuration(self::SECONDS)
            ->withIdleTimeout(self::SECONDS)
            ->sendRequest($request);
        $data = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($data)) {
            throw new RuntimeException('Le modèle de lecture vidéo a répondu ' . $response->getStatusCode() . '.');
        }
        $cost = $data['usage']['cost'] ?? null;
        if (is_numeric($cost)) {
            $this->meter?->charge('text', ['real:video_reading' => (float) $cost], $model);
        }
        $sheet = trim((string) ($data['choices'][0]['message']['content'] ?? ''));
        // A sheet without its shots is not a reading: better the transcript than a half-sheet taken as whole.
        if (!str_contains($sheet, '## Plans')) {
            throw new RuntimeException('Le modèle de lecture vidéo n\'a pas rendu de fiche complète.');
        }

        return $sheet;
    }

    /**
     * @param list<string> $command Run without a shell: no argument is ever interpreted.
     * @return string what ffmpeg wrote on its error output (its measures)
     */
    private function run(array $command): string
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'ffmpeg');
        try {
            $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', $log, 'w']], $pipes);
            if (!is_resource($process)) {
                throw new RuntimeException('La lecture de la vidéo n\'a pas pu démarrer.');
            }
            $end = microtime(true) + self::SECONDS;
            while (($status = proc_get_status($process))['running']) {
                if (microtime(true) > $end) {
                    proc_terminate($process);
                    proc_close($process);
                    throw new RuntimeException('La vidéo a pris trop de temps à préparer.');
                }
                usleep(50_000);
            }
            proc_close($process);
            if ($status['exitcode'] !== 0) {
                throw new RuntimeException('La vidéo n\'a pas pu être lue (format non reconnu ?).');
            }

            return (string) file_get_contents($log);
        } finally {
            @unlink($log);
        }
    }

    private function ffmpeg(): string
    {
        return $this->ffmpeg ?: '/usr/bin/ffmpeg';
    }
}
