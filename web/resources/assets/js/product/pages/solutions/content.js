import { IconCalculator as Calculator, IconClipboardCheck as ClipboardCheck, IconSpeakerphone as Megaphone, IconUserPlus as UserPlus } from '@tabler/icons-react';
import { __ } from '../../../base/translate';

// The use-case pages (/solutions/:slug): one need of a company, told with the modules that answer it. Every claim is
// one the product pages already make (pages/modules/content.js, checked in the code): nothing new is promised here.
// `episode` is the drawing of story/episodes.js in the hero; `modules` are the product pages it leads to; the scenes of `story` are in SolutionPage.jsx, so that the menu
// of the landing does not load them.
// The server must know each slug too (SolutionPageRequestHandler.php), for the 200 and the page title.
export const solutionPages = () => [
    {
        slug: 'integration',
        icon: UserPlus,
        name: __('Onboarding new hires'),
        menu: __('A welcome course, your procedures and an assistant from day one'),
        episode: 'course',
        work: __('The agent builds'),
        title: [__('Your new hires,'), __('up to speed without waiting.')],
        sub: __('A welcome course built from your software and your procedures, assigned on arrival, and an assistant that answers their questions.'),
        pain: [
            __('Each new hire takes a colleague\'s time to be shown the same screens.'),
            __('The first weeks depend on who is available.'),
            __('Nobody knows what the new hire has really seen.'),
        ],
        story: [
            { title: __('Your procedures, written once'), text: __('Drop your existing documents: the steps and who does them come out, ready to correct and publish.') },
            { title: __('A welcome course'), text: __('The tutorials of your software filmed by the agent, the lessons and the quizzes, gathered module by module.') },
            { title: __('Assigned on arrival'), text: __('To the new hire or the team, with a due date and reminders: you see who started and who finished.') },
            { title: __('Their questions, answered in the tool'), text: __('The In-The-Flow Copilot (Chrome/Edge & Windows Alt+Space) and assistant guide new hires directly inside your software.') },
        ],
        modules: ['formations', 'sop-studio', 'apprenants', 'agents-live'],
        faq: [
            { q: __('Can we reuse our welcome documents?'), a: __('Yes: a Word or PDF document keeps its titles and its lists. A scanned page is refused, because its text cannot be read.') },
            { q: __('How do we know what the new hire has followed?'), a: __('The tracking shows who started, who finished and who is late, and a certificate closes each course.') },
            { q: __('Do new hires need to install anything?'), a: __('No: they follow their courses in the browser, on a computer or a phone.') },
        ],
    },
    {
        slug: 'rh-qualite',
        icon: ClipboardCheck,
        name: __('HR and quality procedures'),
        menu: __('One version of each procedure, read by all, and the proof it is known'),
        episode: 'sop',
        work: __('The agent structures'),
        title: [__('Your procedures,'), __('known by everyone, and proven.')],
        sub: __('One version of each procedure, corrected together and published with its history. A course and its quiz prove it is known.'),
        pain: [
            __('Procedures sleep in documents nobody opens.'),
            __('Each team keeps its own version.'),
            __('When a procedure changes, nobody knows who knows the new one.'),
        ],
        story: [
            { title: __('Import or describe'), text: __('A Word or PDF file keeps its structure; or the agent writes a first draft as you describe.') },
            { title: __('Correct it together'), text: __('Live editing, comments and roles: each step says who does it.') },
            { title: __('Publish'), text: __('Every publication is a version, with its history; your teams read the new one.') },
            { title: __('Prove it is known, audit-ready'), text: __('Add quizzes, oral compliance roleplays with trainer sign-off, delta recertification on updates, and export a 1-click audit dossier.') },
        ],
        modules: ['sop-studio', 'formations', 'capsules', 'apprenants'],
        faq: [
            { q: __('Who can read or edit a procedure?'), a: __('You choose: the whole company, teams, roles or people, each with reading, editing or publishing rights.') },
            { q: __('Do employees find the answer without reading everything?'), a: __('Yes: once published, the procedure is read by their assistant, which answers their questions from it.') },
            { q: __('Can a procedure become a film?'), a: __('Yes: a PDF guide, a diagram of the steps or a filmed tutorial is made from the procedure, and Capsules turns a message into an animated film in your style.') },
        ],
    },
    {
        slug: 'erp-comptabilite',
        icon: Calculator,
        name: __('Accounting and ERP'),
        menu: __('Your software filmed by the agent, and filmed again when it changes'),
        episode: 'tutorial',
        work: __('The agent films'),
        title: [__('Your accounting software and your ERP,'), __('learned on screen.')],
        sub: __('The agent opens your software, performs the task and films it. When a new version comes out, only what changed is filmed again.'),
        pain: [
            __('Each new entry or closing means showing the same screens again.'),
            __('Every software update makes the material wrong.'),
            __('Key users answer the same questions all year.'),
        ],
        story: [
            { title: __('Describe the task'), text: __('The software, the task and the audience; or drop an existing procedure.') },
            { title: __('Validate the outline'), text: __('The modules and the lessons the agent proposes, to correct in one sentence.') },
            { title: __('The agent films it'), text: __('The filmed tutorials, the lessons and the quizzes, module by module.') },
            { title: __('Practice safely before production'), text: __('Learners rehearse on clickable Mirror simulations and isolated sandboxes, and get live help from the In-The-Flow Copilot.') },
        ],
        modules: ['formations', 'apprenants', 'sop-studio', 'agents-live'],
        faq: [
            { q: __('What happens when our software is updated?'), a: __('The agent replays your scenarios on the new version, finds the chapters whose screen changed and films only those again. Your teams keep the previous video until you validate the new one.') },
            { q: __('Can the agent make a payment or delete something?'), a: __('Not if you forbid it: you list what it must never do, software by software. A recording starts only once you have approved its scenario.') },
            { q: __('Can we add our own videos and documents?'), a: __('Yes: your videos and documents become lessons, next to the tutorials the agent films.') },
        ],
    },
    {
        slug: 'ventes',
        icon: Megaphone,
        name: __('Training sales teams'),
        menu: __('Capsules for each offer, live sessions and a demo agent'),
        episode: 'webinar',
        work: __('The agent speaks'),
        title: [__('Your sales teams,'), __('ready for each new offer.')],
        sub: __('An animated capsule for each offer, sessions hosted live by an agent with their replay, and a demo agent that presents your product to your prospects.'),
        pain: [
            __('Each new offer has to be presented to every salesperson.'),
            __('A trainer can only be in one session at a time.'),
            __('Product demos depend on the few who know them well.'),
        ],
        story: [
            { title: __('A capsule for each offer'), text: __('Describe the message and approve the script, scene by scene: the agent animates, voices and edits the film in your style.') },
            { title: __('The agent hosts it live'), text: __('It speaks and listens; raised hands get the floor one at a time.') },
            { title: __('The replay stays'), text: __('For those who missed the session, on the same page.') },
            { title: __('AI Oral Roleplay for objections'), text: __('Sales reps rehearse real calls aloud against demanding AI personas and get deterministic rubric feedback with timestamped citations.') },
            { title: __('Demo mode'), text: __('The agent shows your product on screen while it talks, and answers your prospects.') },
        ],
        modules: ['capsules', 'agents-live', 'formations', 'apprenants'],
        faq: [
            { q: __('Does the agent really speak live?'), a: __('Yes: it speaks and listens in real time. Raised hands are taken in turn, each with a limited speaking time.') },
            { q: __('Can it present our product to prospects?'), a: __('Yes: in demo mode, the agent shows your product on screen while it talks, and answers the questions of the people who registered.') },
            { q: __('Can we change a capsule afterwards?'), a: __('Ask for a retouch in the chat: the agent redoes only what you asked for.') },
        ],
    },
];

export const findSolutionPage = (slug) => solutionPages().find((p) => p.slug === slug) ?? null;
export const solutionPath = (slug) => `/solutions/${slug}`;
