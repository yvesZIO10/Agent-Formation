import { useState } from 'react';
import { Database, FileText, FileVideo, Globe, Lightbulb, Presentation, Sheet } from 'lucide-react';
import { __ } from '../../base/translate';
import { EmptyState, LoadError, Loading, PageHeader } from '../common';
import { api, cn, dateTimeOf, useResource } from '../lib';
import { useConversations, useSession } from '../shell';
import { examples, templates } from '../templates';

const icons = { FileText, Sheet, Presentation, Database, Globe };

/** A tab of the page, in the pills of the reference design. */
function Tabs({ value, onChange, tabs }) {
    return (
        <div className="mb-6 flex flex-wrap gap-2" role="tablist">
            {tabs.map((tab) => (
                <button
                    key={tab.id}
                    type="button"
                    role="tab"
                    aria-selected={value === tab.id}
                    onClick={() => onChange(tab.id)}
                    className={cn(
                        'h-9 rounded-full border px-4 text-sm transition-colors duration-150',
                        value === tab.id ? 'border-transparent bg-fill-2 text-label-1' : 'border-stroke text-label-2 hover:bg-fill-1',
                    )}
                >
                    {tab.label}
                </button>
            ))}
        </div>
    );
}

function Tile({ icon: Icon, title, meta, text, onClick, action }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className="grid content-start gap-2 rounded-lg border border-stroke bg-surface p-4 text-left transition-[box-shadow,border-color] duration-150 hover:border-separator hover:shadow-float"
        >
            <span className="flex items-center gap-2 text-xs text-label-3">
                {Icon && <Icon className="size-4" />}
                {meta}
            </span>
            <span className="text-sm font-semibold text-label-1">{title}</span>
            {text && <span className="line-clamp-3 text-sm text-label-2">{text}</span>}
            {action && <span className="mt-1 text-sm text-primary">{action}</span>}
        </button>
    );
}

/** The tutorials of the company already made: one click asks for a new one from the same request. */
function Made({ workspace, onUse }) {
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/training-requests`),
        workspace.id,
    );
    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }
    const made = data.data.filter((r) => r.status === 'completed');
    if (made.length === 0) {
        return (
            <EmptyState icon={FileVideo} title={__('No tutorial yet')}>
                {__('Your finished tutorials will show here, to watch again or to start a new request from them.')}
            </EmptyState>
        );
    }
    return (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {made.map((r) => (
                <Tile
                    key={r.id}
                    icon={FileVideo}
                    meta={dateTimeOf(r.created_at)}
                    title={r.prompt}
                    action={__('Start a request from it')}
                    onClick={() => onUse(r.prompt)}
                />
            ))}
        </div>
    );
}

export function Inspiration() {
    const { workspace } = useSession();
    const { create } = useConversations();
    const [tab, setTab] = useState('templates');

    return (
        <>
            <PageHeader title={__('Inspiration')} description={__('Your tutorials, requests ready to use, and what the agent knows how to do.')} />
            <Tabs
                value={tab}
                onChange={setTab}
                tabs={[
                    { id: 'templates', label: __('Templates') },
                    { id: 'made', label: __('Your tutorials') },
                    { id: 'examples', label: __('Examples') },
                ]}
            />
            {tab === 'templates' && (
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {templates().map((t) => (
                        <Tile
                            key={t.title}
                            icon={icons[t.icon]}
                            meta={t.software}
                            title={t.title}
                            text={t.prompt}
                            action={__('Use this template')}
                            onClick={() => create(t.prompt)}
                        />
                    ))}
                </div>
            )}
            {tab === 'made' && <Made workspace={workspace} onUse={(prompt) => create(prompt)} />}
            {tab === 'examples' && (
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {examples().map((e) => (
                        <Tile key={e.title} icon={Lightbulb} meta={__('Example')} title={e.title} text={e.text} />
                    ))}
                </div>
            )}
        </>
    );
}

/** The entry to the page, under the empty composer, as in the reference design. */
export function InspirationButton({ onClick }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className="mx-auto flex h-9 items-center gap-1.5 rounded-full bg-warning/10 px-4 text-sm text-warning transition-colors duration-150 hover:bg-warning/15 [&_svg]:size-4"
        >
            <Lightbulb />
            {__('Explore inspiration')}
        </button>
    );
}
