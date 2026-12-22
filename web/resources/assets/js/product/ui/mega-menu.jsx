import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { IconArrowUpRight as ArrowUpRight, IconChevronDown as ChevronDown } from '@tabler/icons-react';
import { cn } from '../lib';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from './dropdown-menu';
import { Badge, badgeLink } from './misc';

const SPA_MENU_ROUTE = /^\/(?:$|tarifs|contact|securite|login|signup|guides(?:\/[^.#?]+)?|aide(?:\/[^.#?]+)?|nouveautes|webinaires|produit\/[^#?]+|solutions\/[^#?]+|formations(?:\/.*)?)(?:\?.*)?$/;

function MenuLink({ href, onNavigate, children, ...props }) {
    if (typeof href === 'string' && SPA_MENU_ROUTE.test(href)) {
        return <Link to={href} onClick={onNavigate} {...props}>{children}</Link>;
    }
    return <a href={href} onClick={onNavigate} {...props}>{children}</a>;
}

/**
 * A menu of the public header that opens wide, as on Firecrawl: titled columns separated by hairlines, each entry
 * with its icon, its name, one line of what it does and, if any, small links into the page; and a column of
 * featured cards, the first one in the accent. Built on our DropdownMenu, so it keeps its keyboard, focus and motion.
 * It opens on hover (with a mouse) as well as on click and with the keyboard; it waits a moment before closing, so the
 * pointer can cross the gap to the panel, which stands a little below the header.
 * menu = { label, columns: [{ title, items: [{ label, text, href, icon, tags: [{ label, href }] }] }],
 *          featured: [{ badge, title, text, href, accent }] }
 */
export function MegaMenu({ menu, triggerClassName }) {
    const cols = menu.columns.length + (menu.featured?.length ? 1 : 0);
    const [open, setOpen] = useState(false);
    const timer = useRef(null);
    const stay = () => window.clearTimeout(timer.current);
    const enter = (e) => { if (e.pointerType === 'mouse') { stay(); setOpen(true); } };
    const leave = (e) => { if (e.pointerType === 'mouse') { stay(); timer.current = window.setTimeout(() => setOpen(false), 220); } };
    useEffect(() => stay, []);
    return (
        <DropdownMenu modal={false} open={open} onOpenChange={setOpen}>
            <DropdownMenuTrigger
                onPointerEnter={enter}
                onPointerLeave={leave}
                // opened by the hover, a click with the mouse keeps it open instead of closing it
                onPointerDown={(e) => { if (e.pointerType === 'mouse' && open) e.preventDefault(); }}
                className={cn(triggerClassName, 'outline-none data-[state=open]:text-[var(--ds-text-primary)] [&[data-state=open]>svg]:rotate-180')}
            >
                {menu.label}<ChevronDown className="size-3.5 transition-transform duration-200" aria-hidden />
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="center"
                sideOffset={26}
                onPointerEnter={enter}
                onPointerLeave={leave}
                // an invisible bridge over the gap above the panel, so the pointer never « leaves » on its way down
                className="grid overflow-visible p-0 before:absolute before:inset-x-0 before:-top-7 before:h-7 before:content-['']"
                style={{ width: `min(${cols * 320}px, calc(100vw - 2rem))`, gridTemplateColumns: `repeat(${cols}, minmax(0, 1fr))` }}
            >
                {menu.columns.map((col, c) => (
                    <div key={col.title} className={cn('flex min-w-0 flex-col', c > 0 && 'border-l border-[var(--ds-border-divider)] dark:border-white/[0.08]')}>
                        <p className="border-b border-[var(--ds-border-divider)] px-6 py-4 text-[13px] text-[var(--ds-text-muted)] dark:border-white/[0.08]">{col.title}</p>
                        {col.items.map((item) => {
                            const Icon = item.icon;
                            return (
                                <div key={item.href} className="group/item flex flex-col gap-2 border-b border-[var(--ds-border-divider)] px-3 py-2 last:border-b-0 dark:border-white/[0.08]">
                                    <DropdownMenuItem asChild className="h-auto items-start gap-3 rounded-lg px-3 py-2.5 data-[highlighted]:bg-[var(--ds-fill-ghost-hover)] [&_svg]:size-[18px]">
                                        <MenuLink href={item.href} onNavigate={() => setOpen(false)}>
                                            {Icon && <Icon className="mt-0.5 shrink-0 !text-[var(--ds-brand)]" stroke={1.5} aria-hidden />}
                                            <span className="grid min-w-0 gap-0.5">
                                                <span className="text-[15px] font-medium text-[var(--ds-text-primary)] transition-colors group-hover/item:text-[var(--ds-brand)]">{item.label}</span>
                                                {item.text && <span className="text-sm leading-5 text-[var(--ds-text-secondary)]">{item.text}</span>}
                                            </span>
                                        </MenuLink>
                                    </DropdownMenuItem>
                                    {item.tags?.length > 0 && (
                                        <div className="flex flex-wrap gap-1.5 pb-1 pl-[42px]">
                                            {item.tags.map((tag) => (
                                                <DropdownMenuItem key={tag.href} asChild className={cn(badgeLink, 'h-auto gap-1 px-2 py-0.5 data-[highlighted]:bg-[var(--ds-fill-ghost-hover)] [&_svg]:size-3')}>
                                                    <MenuLink href={tag.href} onNavigate={() => setOpen(false)}>{tag.label}<ArrowUpRight aria-hidden /></MenuLink>
                                                </DropdownMenuItem>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                ))}
                {menu.featured?.length > 0 && (
                    <div className="flex min-w-0 flex-col border-l border-[var(--ds-border-divider)] dark:border-white/[0.08]">
                        <p className="border-b border-[var(--ds-border-divider)] px-6 py-4 text-[13px] text-[var(--ds-text-muted)] dark:border-white/[0.08]">{menu.featuredTitle}</p>
                        {menu.featured.map((f) => (
                            <DropdownMenuItem
                                key={f.href}
                                asChild
                                className={cn(
                                    'group/feat relative h-auto flex-col items-start gap-3 rounded-none px-6 py-6',
                                    f.accent
                                        ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)] data-[highlighted]:bg-[var(--ds-brand-emphasized)] [&_svg]:!text-[var(--ds-on-brand)]'
                                        : 'border-b border-[var(--ds-border-divider)] last:border-b-0 data-[highlighted]:bg-[var(--ds-fill-ghost-hover)]',
                                )}
                            >
                                <MenuLink href={f.href} onNavigate={() => setOpen(false)}>
                                    <ArrowUpRight className="absolute right-5 top-5 transition-transform group-hover/feat:-translate-y-0.5 group-hover/feat:translate-x-0.5" aria-hidden />
                                    {f.badge && <Badge variant="outline" className={cn(f.accent ? 'border-white/60 text-white' : 'border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]')}>{f.badge}</Badge>}
                                    <span className={cn('font-editorial text-[22px] leading-tight', f.accent ? 'text-white' : 'text-[var(--ds-text-primary)]')}>{f.title}</span>
                                    {f.text && <span className={cn('text-sm leading-5', f.accent ? 'text-white/85' : 'text-[var(--ds-text-secondary)]')}>{f.text}</span>}
                                </MenuLink>
                            </DropdownMenuItem>
                        ))}
                    </div>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
