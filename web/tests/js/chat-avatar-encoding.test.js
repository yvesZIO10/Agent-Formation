import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { describe, it, expect } from 'vitest';

const templates = [
    'resources/views/templates/app/chat.twig',
    'resources/views/snippets/cards/message.twig',
    'resources/views/snippets/chat/composer.twig',
    'resources/views/snippets/chat/modals.twig',
    'resources/views/templates/admin/settings/features/chat.twig',
];
const expressions = templates.flatMap(file => [...readFileSync(file, 'utf8').matchAll(
    /(?:x-data|:src|:title|x-text|x-tooltip\.placement)="([^"\n]*\{\{[^"\n]*option\.features\.chat\.(avatar|name)[^"\n]*)"/g,
)].map(match => ({ expression: match[1], field: match[2] })));

const render = String.raw`
require getcwd() . '/vendor/autoload.php';
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$twig = new Twig\Environment(new Twig\Loader\ArrayLoader(), ['autoescape' => 'html']);
$twig->addFunction(new Twig\TwigFunction('p__', fn($context, $text) => $text));
$result = [];
foreach ($input['expressions'] as $row) {
    $html = $twig->createTemplate($row['expression'])->render(['option' => ['features' => ['chat' => $input['chat']]]]);
    $result[] = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}
echo json_encode($result, JSON_THROW_ON_ERROR);
`;

describe('chat identity values in Alpine expressions', () => {
    it.each([
        { avatar: String.raw`\uploads\01a09792-751a-715f-8dfb-988626c004e7.jpg`, name: 'AW - Chat' },
        { avatar: '/uploads/a"b\'c` ${1+1}.jpg', name: 'Nom "cité" ` ${1+1}\nÉquipe' },
    ])('preserves $name and its avatar as data after Twig and JavaScript parsing', async chat => {
        expect(expressions.length).toBe(8);
        const rendered = JSON.parse(execFileSync('php', ['-r', render], {
            input: JSON.stringify({ expressions, chat }), encoding: 'utf8',
        }));
        const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor;
        for (const [index, expression] of rendered.entries()) {
            const value = await new AsyncFunction('options', 'assistant', `return (${expression});`)({}, null);
            expect(value?.chat ? value.chat.avatar : value).toBe(chat[expressions[index].field]);
        }
    });
});
