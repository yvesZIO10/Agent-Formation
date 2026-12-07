import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { CREDITS_EXHAUSTED, api, humanError } from '../lib';
import { Button } from './button';
import { Dialog, DialogContent } from './dialog';

/**
 * Crédit unifié, PR 4: whatever was refused for want of credit (chat, voice, film, upload), one dialog says it. The
 * owner recharges; anyone else asks the owner, who gets an e-mail.
 */
export function CreditsExhaustedDialog({ role, workspace }) {
    const navigate = useNavigate();
    const [open, setOpen] = useState(false);
    // PR 4b: the company has credit, but this member reached the cap the owner set for them.
    const [cap, setCap] = useState(false);
    const [busy, setBusy] = useState(false);
    const owner = role === 'owner';

    useEffect(() => {
        const heard = (event) => {
            setCap(event.detail?.code === 'member_credits_exhausted');
            setOpen(true);
        };
        window.addEventListener(CREDITS_EXHAUSTED, heard);
        return () => window.removeEventListener(CREDITS_EXHAUSTED, heard);
    }, []);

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

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogContent
                title={cap ? __('Your credit cap for these 30 days is reached.') : __('The credit of the company is used up.')}
                description={cap
                    ? (owner ? __('Raise or remove your cap on the Subscription page.') : __('The owner of the company set it. Ask them to raise it in one click: they get an e-mail.'))
                    : (owner ? __('Recharge it to go on: a pack or any amount, added at once.') : __('Only the owner of the company recharges it. Ask them in one click: they get an e-mail.'))}
            >
                <div className="flex justify-end gap-2 pb-3">
                    <Button variant="outline" onClick={() => setOpen(false)}>{__('Close')}</Button>
                    {owner ? (
                        <Button onClick={() => { setOpen(false); navigate('/app/billing'); }} data-testid="credits-recharge">{cap ? __('See the caps') : __('Recharge')}</Button>
                    ) : (
                        <Button busy={busy} onClick={ask} data-testid="credits-ask">{cap ? __('Ask to raise my cap') : __('Ask for a recharge')}</Button>
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}
