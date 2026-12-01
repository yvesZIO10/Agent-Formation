import { ArrowRight, Award, FileText, Film, Hand, ListChecks, MousePointer2, Play } from 'lucide-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { CornerBrackets } from './ConversePrimitives';

/**
 * The four productions, told in three drawings each: you ask, the agent works, you get. Marketing illustrations,
 * not the screens of the app (the founder, 01/12/2026): a few shapes, a few words, one idea per card.
 */

export const paper = 'border-[#E5E4DF] bg-[#F8F7F4] dark:border-white/[0.1] dark:bg-[#0B0B0C]';
export const ink = 'bg-[#111111]/12 dark:bg-white/15';

/** A line of text, drawn as a bar. */
export function Bar({ w, className }) {
    return <span className={cn('block h-1.5 rounded-full', ink, className)} style={{ width: w }} />;
}

/** Sound, as bars that breathe. */
export function Wave({ bars = 24, className }) {
    return (
        <span className={cn('flex h-6 items-center gap-[3px]', className)}>
            {Array.from({ length: bars }, (_, i) => (
                <span key={i} className="mini-wave h-full w-[2px] rounded-full bg-[#FA5D19]" style={{ animationDelay: `${(i * 137) % 900}ms` }} />
            ))}
        </span>
    );
}

function Card({ step, label, d, children }) {
    return (
        <div
            className="mini-in relative flex flex-col lg:min-h-[230px] gap-4 border border-[#E5E4DF] bg-white p-4 sm:p-5 dark:border-white/[0.1] dark:bg-[#121214]"
            style={{ animationDelay: `${d}ms` }}
        >
            <CornerBrackets />
            <span className="inline-flex items-center gap-2 font-mono text-[10px] font-medium uppercase tracking-[0.1em] text-[#66645E] dark:text-[#A1A1AA]">
                <span className="text-[#FA5D19]">0{step}</span>
                {label}
            </span>
            <div className="flex flex-1 flex-col justify-center gap-3">{children}</div>
        </div>
    );
}

/** You ask, the agent works, you get: three cards and the arrows between them. */
function Flow({ ask, work, workLabel, get }) {
    const arrow = (d) => (
        <ArrowRight className="mini-in mx-auto size-4 shrink-0 rotate-90 text-[#FA5D19] lg:rotate-0" style={{ animationDelay: `${d}ms` }} aria-hidden />
    );
    return (
        <div aria-hidden="true" className="grid select-none items-center gap-3 lg:grid-cols-[minmax(0,0.8fr)_auto_minmax(0,1fr)_auto_minmax(0,1fr)]">
            <Card step={1} label={__('You ask')} d={0}>
                <p className="rounded-2xl rounded-br-md bg-[#F1F0EB] px-4 py-3 text-[15px] font-medium leading-snug text-[#111111] dark:bg-white/[0.07] dark:text-[#F5F5F4]">{ask}</p>
            </Card>
            {arrow(350)}
            <Card step={2} label={workLabel} d={500}>{work}</Card>
            {arrow(850)}
            <Card step={3} label={__('You get')} d={1000}>{get}</Card>
        </div>
    );
}

/** A rendered video: a dark frame, a play button, and its progress. */
function Video({ children }) {
    return (
        <div className="overflow-hidden rounded-lg border border-transparent bg-[#111111] dark:border-white/[0.1] dark:bg-[#0B0B0C]">
            <div className="relative flex aspect-video items-center justify-center">{children}</div>
            <div className="h-1 bg-white/15"><span className="mini-progress block h-full bg-[#FA5D19]" /></div>
        </div>
    );
}

export function Chip({ icon: Icon, children }) {
    return (
        <span className={cn('inline-flex items-center gap-1.5 border px-2.5 py-1 font-mono text-[10px] uppercase tracking-[0.06em] text-[#111111] dark:text-white/90', paper)}>
            <Icon className="size-3 text-[#FA5D19]" />
            {children}
        </span>
    );
}

/** A software, drawn as a window: the pointer of the agent types in a field and clicks, while it is recorded. */
export function AgentWindow() {
    return (
        <div className={cn('relative h-[150px] overflow-hidden rounded-lg border', paper)}>
            <div className="flex h-7 items-center gap-1.5 border-b border-[#E5E4DF] px-3 dark:border-white/[0.1]">
                <span className={cn('size-1.5 rounded-full', ink)} /><span className={cn('size-1.5 rounded-full', ink)} /><span className={cn('size-1.5 rounded-full', ink)} />
                <span className="ml-auto inline-flex items-center gap-1.5 font-mono text-[9px] font-medium text-[#FA5D19]"><span className="mini-pulse size-1.5 rounded-full bg-[#FA5D19]" />REC</span>
            </div>
            <div className="grid gap-3 p-4">
                <Bar w="45%" />
                <span className="flex h-6 w-[70%] items-center rounded border border-[#FA5D19] px-2"><span className="mini-type block h-1.5 max-w-[60%] rounded-full bg-[#FA5D19]/70" /></span>
                <span className="h-6 w-16 rounded bg-[#111111] dark:bg-white/85" />
            </div>
            <div className="mini-cursor absolute left-0 top-0">
                <span className="mini-click absolute -left-2 -top-2 size-6 rounded-full border-2 border-[#FA5D19]" />
                <MousePointer2 className="relative size-4 fill-white text-[#111111]" />
            </div>
        </div>
    );
}

/** Software tutorial: the pointer of the agent does the task in a software while it is recorded. */
export function TutorialVignette() {
    return (
        <Flow
            ask={__('Film how to enter a supplier invoice.')}
            workLabel={__('The agent films')}
            work={(
                <AgentWindow />
            )}
            get={(
                <>
                    <Video><span className="flex size-10 items-center justify-center rounded-full bg-[#FA5D19] text-white"><Play className="size-4 fill-current" /></span></Video>
                    <div className="flex flex-wrap gap-1.5"><Chip icon={FileText}>{__('PDF guide')}</Chip><Chip icon={ListChecks}>{__('Quiz')}</Chip></div>
                </>
            )}
        />
    );
}

/** Video capsule: three scenes are composed in turn, then mixed with a voice and a music. */
export function CapsuleVignette() {
    return (
        <Flow
            ask={__('A 45-second capsule to welcome new hires.')}
            workLabel={__('The agent edits')}
            work={(
                <>
                    <div className="grid grid-cols-3 gap-2">
                        {[0, 1, 2].map((i) => (
                            <div key={i} className={cn('relative flex aspect-video items-center justify-center rounded-md border', paper)}>
                                <span className={cn('mini-turn3 absolute inset-0 rounded-md border-2 border-[#FA5D19] bg-[#FA5D19]/10', i === 0 && 'mini-turn-first')} style={{ animationDelay: `${i * 2}s` }} />
                                <span className="font-mono text-[10px] text-[#66645E] dark:text-[#A1A1AA]">0{i + 1}</span>
                            </div>
                        ))}
                    </div>
                    <div className="grid gap-1.5">
                        <div className="flex gap-1"><span className="h-2.5 flex-[3] rounded-sm bg-[#FA5D19]" /><span className={cn('h-2.5 flex-[2] rounded-sm', ink)} /><span className={cn('h-2.5 flex-[4] rounded-sm', ink)} /></div>
                        <div className="flex gap-1"><span className={cn('h-2.5 flex-[5] rounded-sm', ink)} /><span className={cn('h-2.5 flex-[4] rounded-sm', ink)} /></div>
                    </div>
                </>
            )}
            get={(
                <>
                    <Video><span className="text-2xl font-bold uppercase tracking-tight text-white">{__('Day 1')}</span></Video>
                    <div className="grid gap-1 font-mono text-[10px] uppercase tracking-[0.08em] text-[#66645E] dark:text-[#A1A1AA]">
                        <span className="flex items-center gap-3"><span className="w-14">{__('Voice')}</span><Wave bars={22} className="h-4" /></span>
                        <span className="flex items-center gap-3"><span className="w-14">{__('Music')}</span><Wave bars={22} className="h-4 opacity-50" /></span>
                    </div>
                </>
            )}
        />
    );
}

/** Live webinar: one agent speaks, everybody listens, a raised hand waits for its turn. */
export function LiveVignette() {
    return (
        <Flow
            ask={__('A live onboarding session, every day.')}
            workLabel={__('The agent speaks')}
            work={(
                <div className="flex flex-col items-center gap-4">
                    <span className="relative flex size-16 items-center justify-center">
                        <span className="mini-ring absolute inset-0 rounded-full border border-[#FA5D19]" />
                        <span className="mini-ring absolute inset-0 rounded-full border border-[#FA5D19]" style={{ animationDelay: '1.2s' }} />
                        <span className="relative size-12 rounded-full bg-[#FA5D19]" />
                    </span>
                    <Wave />
                    <span className="inline-flex items-center gap-1.5 font-mono text-[10px] font-medium uppercase tracking-[0.1em] text-[#FA5D19]"><span className="mini-pulse size-1.5 rounded-full bg-[#FA5D19]" />{__('Live')} 24/7</span>
                </div>
            )}
            get={(
                <>
                    <div className="grid grid-cols-6 gap-2">
                        {Array.from({ length: 12 }, (_, i) => (
                            <span key={i} className={cn('relative aspect-square rounded-full', i === 3 ? 'bg-[#FA5D19]/15 ring-2 ring-[#FA5D19]' : ink)}>
                                {i === 3 && <Hand className="mini-pulse absolute inset-0 m-auto size-3.5 text-[#FA5D19]" />}
                            </span>
                        ))}
                    </div>
                    <div className="flex flex-wrap gap-1.5"><Chip icon={Hand}>{__('Raised hand')} · #1</Chip></div>
                </>
            )}
        />
    );
}

/** Full course: the programme is built module after module, down to the certificate. */
export function CourseVignette() {
    const rows = [[Film, '70%'], [Film, '55%'], [FileText, '62%'], [ListChecks, '40%']];
    return (
        <Flow
            ask={__('The onboarding course for our accountants.')}
            workLabel={__('The agent builds')}
            work={(
                <div className="grid gap-2">
                    {rows.map(([Icon, w], i) => (
                        <div key={w} className={cn('mini-in flex h-9 items-center gap-3 rounded-md border px-3', paper)} style={{ animationDelay: `${900 + i * 350}ms` }}>
                            <Icon className={cn('size-3.5', i === 3 ? 'text-[#FA5D19]' : 'text-[#66645E] dark:text-[#A1A1AA]')} />
                            <Bar w={w} />
                        </div>
                    ))}
                </div>
            )}
            get={(
                <div className={cn('flex flex-col items-center gap-3 rounded-lg border px-4 py-6 text-center', paper)}>
                    <Award className="size-9 text-[#FA5D19]" />
                    <span className="font-editorial text-xl leading-none text-[#111111] dark:text-[#F5F5F4]">{__('Certificate')}</span>
                    <Bar w="60%" />
                    <span className="font-mono text-[10px] uppercase tracking-[0.08em] text-[#FA5D19]">{__('Verified')} ✓</span>
                </div>
            )}
        />
    );
}
