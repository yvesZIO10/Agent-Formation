import { useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { IconGauge as Gauge } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { CREDITS_EXHAUSTED, api, humanError, isMemberCapCode } from '../lib';
import { Button } from './button';
import { Dialog, DialogContent } from './dialog';

/**
 * Crédit unifié: whatever was refused for want of credit (chat, voice, film, roleplay, mirror, cloud capture, upload),
 * one calm dialog explains why and gives the immediate next step (Recharge / Ask owner + View usage).
 */
export function CreditsExhaustedDialog({ role, workspace }) {
    const navigate = useNavigate();
    const [open, setOpen] = useState(false);
    // PR 4b: the company has credit, but this member reached the cap the owner set for them.
    const [cap, setCap] = useState(false);
    const [busy, setBusy] = useState(false);
    const lastFiredRef = useRef(0);
    const owner = role === 'owner';

    useEffect(() => {
        const heard = (event) => {
            const now = Date.now();
            if (open && now - lastFiredRef.current < 1500) {
                return;
            }
            lastFiredRef.current = now;
            setCap(isMemberCapCode(event.detail?.code));
            setOpen(true);
        };
        window.addEventListener(CREDITS_EXHAUSTED, heard);
        return () => window.removeEventListener(CREDITS_EXHAUSTED, heard);
    }, [open]);

    const ask = async () => {
        setBusy(true);
        try {
            await api('POST', `/api/workspaces/${workspace.id}/credits/request`, { cap });
            toast.success(cap ? __('The owner of the company was asked to raise your cap.') : __('The owner of the company was asked to recharge.'));
            setOpen(false);
        } catch (error) {
            if (error.code === 'credits_request_sent') {
                toast.success(__('The owner was already asked this hour.'));
                setOpen(false);
            } else {
                toast.error(humanError(error));
            }
        } finally {
            setBusy(false);
        }
    };

    const go = (to) => {
        setOpen(false);
        navigate(to);
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogContent
                title={cap ? __('Your credit cap for these 30 days is reached.') : __('The credit of the company is used up.')}
                description={cap
                    ? (owner ? __('Raise or remove your cap on the Subscription page.') : __('The owner of the company set it. Ask them to raise it in one click: they get an alert and an e-mail.'))
                    : (owner ? __('Recharge it to go on: a pack or any amount, added at once.') : __('Only the owner of the company recharges it. Ask them in one click: they get an alert and an e-mail.'))}
            >
                <div className="flex flex-wrap items-center justify-between gap-2 pb-3">
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        className="whitespace-nowrap text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]"
                        onClick={() => go('/app/account?tab=usage')}
                        data-testid="credits-see-usage"
                    >
                        <Gauge className="size-3.5" aria-hidden />
                        {__('View usage')}
                    </Button>
                    <div className="flex items-center gap-2">
                        <Button type="button" variant="outline" className="whitespace-nowrap" onClick={() => setOpen(false)}>
                            {__('Close')}
                        </Button>
                        {owner ? (
                            <Button type="button" className="whitespace-nowrap" onClick={() => go('/app/billing')} data-testid="credits-recharge">
                                {cap ? __('See the caps') : __('Recharge')}
                            </Button>
                        ) : (
                            <Button type="button" className="whitespace-nowrap" busy={busy} onClick={ask} data-testid="credits-ask">
                                {cap ? __('Ask to raise my cap') : __('Ask for a recharge')}
                            </Button>
                        )}
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}
