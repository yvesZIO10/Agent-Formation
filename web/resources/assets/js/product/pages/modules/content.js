import { __ } from '../../../base/translate';

// The product pages (/produit/:slug), one per module plus the pages that gather features (decided on 04/12/2026):
// modules: Agents Live, SOP Studio, Capsules; features: Courses (the trainer's side) and Learners. The filmed
// tutorial is the landing page itself. Every claim here was checked in the code of the module: no figure, nothing
// not shipped. `episode` is the drawing of story/episodes.js played with its voice-over (useEpisode.js).
// The server must know each slug too (ProductPageRequestHandler.php), for the 200 and the page title.
export const modulePages = () => [
    {
        slug: 'agents-live',
        kind: 'module',
        name: __('Agents Live'),
        menu: __('Live sessions hosted by an agent, and a demo agent'),
        episode: 'webinar',
        work: __('The agent speaks'),
        title: [__('Live sessions,'), __('hosted by an agent, day and night.')],
        sub: __('One agent presents your software or your topic live, answers by voice and gives the floor in turn, at the hour that suits each person. In demo mode, it presents your product to your prospects.'),
        problem: [
            __('A trainer can only be in one session at a time.'),
            __('Those who join later wait for the next date.'),
            __('Questions go unanswered once the session is over.'),
        ],
        steps: [
            { title: __('Describe the session'), text: __('The topic, the audience and the length, or the product to present.') },
            { title: __('Validate its plan'), text: __('The agent proposes the outline; you correct it and approve it.') },
            { title: __('Share the page'), text: __('A public registration page, with a calendar invite and reminders by e-mail.') },
            { title: __('The agent hosts it live'), text: __('It speaks and listens; raised hands get the floor one at a time.') },
            { title: __('The replay stays'), text: __('For those who missed the session, on the same page.') },
        ],
        gives: [__('Registration page'), __('Calendar invite'), __('Reminders'), __('Raised-hand queue'), __('Replay')],
        faq: [
            { q: __('Does the agent really speak live?'), a: __('Yes: it speaks and listens in real time. Raised hands are taken in turn, each with a limited speaking time.') },
            { q: __('Can it present our product to prospects?'), a: __('Yes: in demo mode, the agent shows your product on screen while it talks, and answers the questions of the people who registered.') },
            { q: __('How many people can attend?'), a: __('You set the number of places of each session; registrations stop when it is full.') },
        ],
    },
    {
        slug: 'sop-studio',
        kind: 'module',
        name: __('SOP Studio'),
        menu: __('Your internal procedures, clear, shared and up to date'),
        episode: 'sop',
        work: __('The agent structures'),
        title: [__('Your procedures,'), __('written once, followed by all.')],
        sub: __('Drop a Word or PDF document, or describe the procedure: the agent draws out the steps and the roles, you correct it together and publish it. Your teams read it, and their assistant answers about it.'),
        problem: [
            __('Procedures sleep in documents nobody opens.'),
            __('Each team keeps its own version.'),
            __('Newcomers ask the same questions again and again.'),
        ],
        steps: [
            { title: __('Import or describe'), text: __('A Word or PDF file keeps its structure; or the agent writes a first draft as you describe.') },
            { title: __('Correct it together'), text: __('Live editing, comments and roles: each step says who does it.') },
            { title: __('Publish'), text: __('Every publication is a version, with its history; your teams read the new one.') },
            { title: __('Produce from it'), text: __('A PDF guide, a diagram of the steps, or a filmed tutorial made from the procedure.') },
        ],
        gives: [__('The procedure, step by step'), __('PDF guide'), __('Diagram'), __('Version history'), __('Read by the assistant')],
        faq: [
            { q: __('Can we import our existing procedures?'), a: __('Yes: a Word or PDF document keeps its titles and its lists. A scanned page is refused, because its text cannot be read.') },
            { q: __('Who can read or edit a procedure?'), a: __('You choose: the whole company, teams, roles or people, each with reading, editing or publishing rights.') },
            { q: __('Do employees find the answer without reading everything?'), a: __('Yes: once published, the procedure is read by their assistant, which answers their questions from it.') },
        ],
    },
    {
        slug: 'capsules',
        kind: 'module',
        name: __('Capsules'),
        menu: __('Animated films, in the style of your company'),
        episode: 'capsule',
        work: __('The agent edits'),
        title: [__('Animated capsules,'), __('without a studio.')],
        sub: __('Describe the message: the agent writes the script, you approve it, then it animates, voices and edits the film in the style of your company.'),
        problem: [
            __('An animated film takes a script, a designer, a voice and an editor.'),
            __('Each new message starts the whole chain again.'),
            __('The look changes from one film to the next.'),
        ],
        steps: [
            { title: __('Describe the message'), text: __('The topic, the audience and the tone; the agent asks what it is missing.') },
            { title: __('Approve the script'), text: __('Scene by scene, with pictures in the chosen style; you ask for changes in the chat.') },
            { title: __('The agent makes the film'), text: __('Animation, voice-over and subtitles; you follow each stage as it goes.') },
            { title: __('Watch it, download it'), text: __('Then ask for a retouch: only what you asked for is done again.') },
        ],
        gives: [__('The film, voiced and subtitled'), __('Your company\'s style'), __('Filmed and animated scenes together'), __('Retouches on request')],
        faq: [
            { q: __('Do we need a designer?'), a: __('No: you choose a style from the library, or have one made from your brand, and every film keeps it.') },
            { q: __('Can we mix it with a filmed tutorial?'), a: __('Yes: hybrid films mix the screens the agent films and animated scenes.') },
            { q: __('Can we change something afterwards?'), a: __('Ask for a retouch in the chat: the agent redoes only what you asked for.') },
        ],
    },
    {
        slug: 'formations',
        kind: 'features',
        name: __('Courses'),
        menu: __('Courses, paths, certificates and updates'),
        episode: 'course',
        work: __('The agent builds'),
        title: [__('Your tutorials become courses,'), __('kept up to date on their own.')],
        sub: __('Modules, lessons, quizzes and certificates around your videos: you assign them to your teams, you follow their progress, and the agent films again what your software changed.'),
        problem: [
            __('Tutorials scattered in folders nobody finds.'),
            __('No way to know who has really been trained.'),
            __('Every software update makes the material wrong.'),
        ],
        steps: [
            { title: __('Describe the course'), text: __('The software, the task and the audience; or drop an existing procedure.') },
            { title: __('Validate the outline'), text: __('The modules and the lessons the agent proposes, to correct in one sentence.') },
            { title: __('The agent builds it'), text: __('The filmed tutorials, the lessons and the quizzes, module by module.') },
            { title: __('Assign and follow'), text: __('To a team or a person, with a due date, reminders and the tracking of each one.') },
        ],
        gives: [__('Modules and lessons'), __('Quizzes'), __('Certificate'), __('SCORM export')],
        features: [
            { title: __('Updated by chapter'), text: __('At each new version of your software, only the chapters whose screen changed are filmed again, and wait for your review.'), lead: true },
            { title: __('Paths and assignments'), text: __('Group courses into paths and assign them to a team or a person, with a due date and reminders.') },
            { title: __('Quizzes and rules'), text: __('A pass mark, attempts and a timer if you want, and lessons unlocked in order.') },
            { title: __('Verifiable certificates'), text: __('Every certificate can be checked online by anyone, with its code.') },
            { title: __('Tracking'), text: __('Who started, who finished and who is late, team by team.') },
            { title: __('Sell your courses'), text: __('Publish a course on the public storefront, with free previews, coupons and payment; your share is paid out to you.') },
            { title: __('SCORM and xAPI'), text: __('Export a course to another learning platform, or send the results to your LRS.') },
            { title: __('Workstations'), text: __('See the PCs that film for you and what they are doing, live.') },
        ],
        faq: [
            { q: __('Can we add our own videos and documents?'), a: __('Yes: your videos and documents become lessons, next to the tutorials the agent films.') },
            { q: __('What happens when our software is updated?'), a: __('The agent replays your scenarios on the new version, finds the chapters whose screen changed and films only those again. Your teams keep the previous video until you validate the new one.') },
            { q: __('Can our courses be sold?'), a: __('Yes, on the public storefront, after a review by the platform: the payment is collected for you and your share is paid out.') },
        ],
    },
    {
        slug: 'apprenants',
        kind: 'features',
        name: __('Learners'),
        menu: __('The assistant, the catalogue, certificates and team tracking'),
        episode: 'learners',
        work: __('The assistant answers'),
        title: [__('Your teams learn'), __('when they need it.')],
        sub: __('An assistant that answers from your courses and procedures and opens the video at the right moment, a catalogue that is easy to search, and a certificate at the end of each course: on a computer or a phone.'),
        problem: [
            __('The answer exists, but nobody finds it in time.'),
            __('The same questions reach the same experts.'),
            __('Training ends without proof.'),
        ],
        steps: [
            { title: __('Ask'), text: __('In their own words, about the software or a course.') },
            { title: __('Get the answer'), text: __('With its source: the course, the procedure and the moment of the video.') },
            { title: __('Follow the course'), text: __('Lessons, quizzes and reminders until the end.') },
            { title: __('Receive the certificate'), text: __('Delivered on its own, and checkable by anyone.') },
        ],
        featuresTitle: __('Everything they find there.'),
        gives: [__('Answers with their source'), __('Video at the right moment'), __('Certificate'), __('On a computer or a phone')],
        features: [
            { title: __('The assistant'), text: __('It answers only from the published courses and procedures of your company, and says so when it does not know.'), lead: true },
            { title: __('Questions that become tutorials'), text: __('A question nothing answers yet reaches your creators, who can turn it into a tutorial.') },
            { title: __('The catalogue'), text: __('All the courses of the company, by category, software, length and level.') },
            { title: __('Quizzes and reminders'), text: __('A quiz to validate each course, and reminders before the due date.') },
            { title: __('Community'), text: __('Notes, announcements, reviews and a forum on each course, with moderation.') },
            { title: __('Team tracking'), text: __('A team leader sees the progress of their team, and only theirs.') },
            { title: __('Certificates'), text: __('Delivered at the end of a course or a path, each with its public check link.') },
            { title: __('On a phone'), text: __('Learners install nothing: they follow their courses in the browser, on a computer or a phone.') },
        ],
        faq: [
            { q: __('Does the assistant make answers up?'), a: __('No: it answers only from your published courses and procedures, and says so when it does not find the answer.') },
            { q: __('Do learners need to install anything?'), a: __('No: they follow their courses in the browser, on a computer or a phone.') },
            { q: __('Can a manager follow their team?'), a: __('Yes: a team leader sees who started, who finished and who is late in their own team.') },
        ],
    },
];

export const findModulePage = (slug) => modulePages().find((p) => p.slug === slug) ?? null;
export const modulePath = (slug) => `/produit/${slug}`;
