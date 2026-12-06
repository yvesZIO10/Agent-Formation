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
    const [busy, setBusy] = useState(false);
    const owner = role === 'owner';

    useEffect(() => {
        const heard = () => setOpen(true);
        window.addEventListener(CREDITS_EXHAUSTED, heard);
        return () => window.removeEventListener(CREDITS_EXHAUSTED, heard);
    }, []);

    const ask = async () => {
        setBusy(true);
        try {
            await api('POST', `/api/workspaces/${workspace.id}/credits/request`, {});
            toast.success(__('The owner of the company was asked to recharge.'));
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
                title={__('The credit of the company is used up.')}
                description={owner
                    ? __('Recharge it to go on: a pack or any amount, added at once.')
                    : __('Only the owner of the company recharges it. Ask them in one click: they get an e-mail.')}
            >
                <div className="flex justify-end gap-2 pb-3">
                    <Button variant="outline" onClick={() => setOpen(false)}>{__('Close')}</Button>
                    {owner ? (
                        <Button onClick={() => { setOpen(false); navigate('/app/billing'); }} data-testid="credits-recharge">{__('Recharge')}</Button>
                    ) : (
                        <Button busy={busy} onClick={ask} data-testid="credits-ask">{__('Ask for a recharge')}</Button>
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}
