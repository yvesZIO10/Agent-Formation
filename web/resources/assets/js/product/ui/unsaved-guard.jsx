import { useCallback, useContext, useEffect, useRef, useState } from 'react';
import { UNSAFE_NavigationContext as NavigationContext } from 'react-router-dom';
import { Button } from './button';
import { Dialog, DialogContent } from './dialog';

/**
 * Back and Forward: the browser has already moved when it says so. The move is undone before the router hears of it, then
 * made again if the person leaves. The listeners of the window run in the order they were added: main.jsx loads this file
 * before it mounts the router. The router numbers its entries in `history.state.idx`.
 */
const guards = [];
const place = () => window.history.state?.idx;
let here;
let undoing = false;
let leaving = false;
window.addEventListener('popstate', (event) => {
    if (undoing) {
        undoing = false;
        event.stopImmediatePropagation();
        return;
    }
    const ask = guards.at(-1);
    const moved = place() - here;
    if (leaving || !ask || !moved) {
        leaving = false;
        here = place();
        return;
    }
    event.stopImmediatePropagation();
    undoing = true;
    window.history.go(-moved);
    ask(() => {
        leaving = true;
        window.history.go(moved);
    });
});

/**
 * One question before any exit that would lose what was typed.
 * `ask(go)` runs `go` at once when nothing is unsaved, else after the choice of the person.
 * Links, `navigate()` and the Back button ask too, and reloading the tab shows the warning of the browser.
 * `save` answers true once saved.
 */
export function useUnsavedGuard({ dirty, save }) {
    const [go, setGo] = useState(null);
    const [busy, setBusy] = useState(false);
    const dirtyRef = useRef(dirty);
    dirtyRef.current = dirty;
    const { navigator } = useContext(NavigationContext);

    const ask = useCallback((next) => {
        if (dirtyRef.current) {
            setGo(() => next);
        } else {
            next();
        }
    }, []);

    useEffect(() => {
        if (!dirty) {
            return undefined;
        }
        const { push, replace } = navigator;
        guards.push(ask);
        here = place();
        navigator.push = (...args) => ask(() => {
            push.apply(navigator, args);
            here = place();
        });
        navigator.replace = (...args) => ask(() => replace.apply(navigator, args));
        const warn = (event) => {
            event.preventDefault();
            event.returnValue = '';
        };
        window.addEventListener('beforeunload', warn);
        return () => {
            guards.splice(guards.indexOf(ask), 1);
            navigator.push = push;
            navigator.replace = replace;
            window.removeEventListener('beforeunload', warn);
        };
    }, [dirty, navigator, ask]);

    const leave = () => {
        setGo(null);
        go();
    };
    const saveAndLeave = async () => {
        setBusy(true);
        const saved = await save();
        setBusy(false);
        if (saved) {
            leave();
        } else {
            setGo(null);
        }
    };

    const dialog = (
        <Dialog open={go !== null} onOpenChange={(open) => !open && !busy && setGo(null)}>
            <DialogContent
                title={"Enregistrer vos changements\u00a0?"}
                description="Votre texte n'est pas encore enregistré. Sans enregistrement, il sera perdu."
                className="max-w-lg"
            >
                <div className="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end" data-testid="unsaved-dialog">
                    <Button type="button" variant="ghost" disabled={busy} onClick={() => setGo(null)}>Continuer à écrire</Button>
                    <Button type="button" variant="outline" disabled={busy} onClick={leave} data-testid="unsaved-discard">Quitter sans enregistrer</Button>
                    <Button type="button" busy={busy} onClick={saveAndLeave} data-testid="unsaved-save">Enregistrer</Button>
                </div>
            </DialogContent>
        </Dialog>
    );

    return { ask, dialog };
}
