import { useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { IconArrowRight as ArrowRight, IconBroadcast as Broadcast, IconSchool as GraduationCap, IconX as X } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { EmptyState, LoadError, Loading } from '../common';
import { api, onPhone, useResource } from '../lib';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { Badge } from '../ui/misc';

const minutes = (ms) => (ms > 0 ? `${Math.max(1, Math.round(ms / 60000))} min` : null);
const count = (n, one, many) => `${n} ${n > 1 ? many : one}`;
const LESSONS = { planned: 'À produire', text: 'Texte', quiz: 'Quiz', link: 'Lien', tutorial: 'Vidéo', simulation: 'Simulation', roleplay: 'Jeu de rôle', webinar: 'Agent live' };

/** What the canvas shows of a course or of a live agent: its programme, read each time, and the way to its page. */
const VIEWS = {
    course: {
        icon: GraduationCap,
        name: 'Formation',
        path: (id) => `/courses/${id}`,
        page: (id) => `/app/courses/${id}`,
        open: 'Ouvrir la formation',
        status: (c) => (c.status === 'published' ? 'Publiée' : 'Brouillon'),
        facts: (c) => {
            const lessons = c.sections.flatMap((s) => s.lessons);
            const planned = lessons.filter((l) => l.type === 'planned').length;
            return [count(lessons.length, 'leçon', 'leçons'), planned > 0 && `${planned} à produire`];
        },
        groups: (c) => c.sections.map((s) => ({ id: s.id, title: s.title, lines: s.lessons.map((l) => ({ id: l.id, title: l.title, said: minutes(l.duration_ms), type: LESSONS[l.type] })) })),
        empty: 'Cette formation n’a pas encore de leçon.',
    },
    webinar: {
        icon: Broadcast,
        name: 'Agent Live',
        path: (id) => `/webinars/${id}`,
        page: (id) => `/app/webinars/${id}`,
        open: 'Ouvrir l’agent',
        status: (w) => ({ draft: 'Brouillon', ended: 'Terminé', archived: 'Archivé' })[w.status] || 'Actif',
        facts: (w) => [w.agent_name, w.duration_min > 0 && `${w.duration_min} min`, w.slides?.length > 0 && count(w.slides.length, 'séquence', 'séquences')],
        groups: (w) => [{ id: 'slides', title: 'Conducteur', lines: (w.slides || []).map((s) => ({ id: s.id, title: s.title, said: minutes((s.duration_sec || 0) * 1000) })) }],
        empty: 'Le conducteur est vide.',
    },
};

export function ObjectCanvas({ workspace, target, onClose }) {
    const navigate = useNavigate();
    const view = VIEWS[target.kind];
    const { data, error, loading, reload } = useResource(() => api('GET', `/api/workspaces/${workspace.id}${view.path(target.id)}`), `${target.kind}:${target.id}:${target.stamp}`);
    const item = data?.data;
    const Icon = view.icon;

    // On a phone the canvas covers the thread: Escape gives it back, as everywhere.
    useEffect(() => {
        const onKey = (e) => {
            if (e.key === 'Escape' && !e.defaultPrevented && !document.querySelector('[role="dialog"], [role="menu"]')) {
                e.preventDefault();
                onClose();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);

    const groups = item ? view.groups(item).filter((g) => g.lines.length > 0) : [];
    return (
        <aside
            className="fixed inset-0 z-40 flex w-full flex-col bg-[var(--ds-surface-1)] md:relative md:inset-auto md:z-auto md:w-[min(48vw,560px)] md:max-w-[calc(100%-360px)] md:border-l md:border-[var(--ds-border-divider)]"
            aria-label={__('Canvas')}
            data-testid="object-canvas"
        >
            <div className="flex h-12 shrink-0 items-center gap-2 border-b border-[var(--ds-border-divider)] px-4">
                <Icon stroke={1.5} className="size-4 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden />
                <p className="min-w-0 flex-1 truncate text-sm font-medium text-[var(--ds-text-primary)]">{item?.title || target.title || view.name}</p>
                <IconButton size="sm" label={__('Close the canvas')} onClick={onClose} autoFocus={onPhone()}><X stroke={1.5} /></IconButton>
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto p-4 sm:p-5">
                {loading && !item && <Loading />}
                {error && !item && (error.status === 404
                    ? <EmptyState icon={Icon} title={`${view.name} introuvable`}>Son contenu a été supprimé depuis.</EmptyState>
                    : <LoadError error={error} retry={reload} />)}
                {item && (
                    <div className="grid gap-5">
                        <div className="grid gap-2">
                            <div className="flex flex-wrap items-center gap-2 text-[13px] text-[var(--ds-text-secondary)]">
                                <Badge variant="outline">{view.status(item)}</Badge>
                                <span>{view.facts(item).filter(Boolean).join(' · ')}</span>
                            </div>
                            {(item.subtitle || item.description) && <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{item.subtitle || item.description}</p>}
                        </div>
                        {groups.length === 0 && <p className="text-sm text-[var(--ds-text-muted)]">{view.empty}</p>}
                        {groups.map((group) => (
                            <section key={group.id} className="grid gap-2">
                                <h3 className="text-sm font-medium text-[var(--ds-text-primary)]">{group.title}</h3>
                                <ol className="divide-y divide-[var(--ds-border-divider)] rounded-[var(--ds-radius-card)] border border-[var(--ds-border)]">
                                    {group.lines.map((line, i) => (
                                        <li key={line.id || i} className="flex items-center gap-3 px-3 py-2.5 text-[13.5px]">
                                            <span className="w-4 shrink-0 text-right text-xs tabular-nums text-[var(--ds-text-muted)]">{i + 1}</span>
                                            <span className="min-w-0 flex-1 text-[var(--ds-text-primary)] [overflow-wrap:anywhere]">{line.title}</span>
                                            <span className="shrink-0 text-xs text-[var(--ds-text-muted)]">{[line.type, line.said].filter(Boolean).join(' · ')}</span>
                                        </li>
                                    ))}
                                </ol>
                            </section>
                        ))}
                    </div>
                )}
            </div>
            {item && (
                <div className="flex shrink-0 justify-end border-t border-[var(--ds-border-divider)] px-4 py-3">
                    <Button variant="primary" size="sm" onClick={() => navigate(view.page(target.id))} data-testid="object-open">{view.open}<ArrowRight stroke={1.5} /></Button>
                </div>
            )}
        </aside>
    );
}
