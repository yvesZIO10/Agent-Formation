import { useEffect, useRef, useState } from 'react';
import { CircleAlert, ShieldOff } from 'lucide-react';
import { __ } from '../base/translate';
import { humanError, useSubmit } from './lib';
import { Button } from './ui/button';
import { DatePicker, DateTimePicker } from './ui/date-picker';
import { Dialog, DialogClose, DialogContent } from './ui/dialog';
import { Input, Label, NumberInput } from './ui/input';
import { Alert, Card, Skeleton } from './ui/misc';

export function PageHeader({ title, description, actions, children }) {
    const slot = children ?? actions;
    return (
        <header className="mb-6 flex flex-wrap items-end justify-between gap-x-6 gap-y-3">
            <div className="min-w-[min(100%,18rem)] flex-1">
                <h1 className="text-2xl font-semibold tracking-tight sm:text-3xl">{title}</h1>
                {description && <p className="mt-1 max-w-2xl text-sm text-muted-foreground">{description}</p>}
            </div>
            {slot && <div className="flex flex-wrap items-center gap-2">{slot}</div>}
        </header>
    );
}

/** What a field checked by the browser says, in our words and under the field, never in the browser's bubble. */
function checkedMessage(input) {
    const v = input.validity;
    if (v.valueMissing) return __('This field is required.');
    if (v.typeMismatch && input.type === 'email') return __('Enter a valid e-mail address.');
    if (v.tooShort) return __('At least :n characters.', { n: input.minLength });
    return input.validationMessage;
}

export function Field({ label, name, hint, error, onInvalid, onInput, ...props }) {
    const [checked, setChecked] = useState(null);
    const invalid = (error && error.param === name) || Boolean(checked);
    const native = {
        onInvalid: (e) => {
            e.preventDefault();
            setChecked(checkedMessage(e.target));
            // The first field to fix takes the focus, as the browser would.
            if (!document.activeElement?.matches(':invalid')) e.target.focus();
            onInvalid?.(e);
        },
        onInput: (e) => {
            setChecked(null);
            onInput?.(e);
        },
    };
    // From the top: beside a taller neighbour in a grid, the label and its field stay together.
    return (
        <div className="grid content-start gap-1.5">
            <Label htmlFor={name}>{label}</Label>
            {props.type === 'number'
                // Our − and +, never the arrows of the browser.
                ? <NumberInput id={name} name={name} aria-invalid={invalid || undefined} {...{ ...props, type: undefined }} />
                : <Input id={name} name={name} aria-invalid={invalid || undefined} {...native} {...props} />}
            {invalid
                ? <p className="text-xs text-destructive">{checked ?? humanError(error)}</p>
                : hint && <p className="text-xs text-muted-foreground">{hint}</p>}
        </div>
    );
}

/** A day, as Field: its label, our calendar (never the browser's), its hint or its error. */
export function DateField({ label, name, hint, error, ...props }) {
    const invalid = error && error.param === name;
    return (
        <div className="grid min-w-0 content-start gap-1.5">
            <Label htmlFor={name}>{label}</Label>
            <DatePicker id={name} name={name} aria-invalid={invalid || undefined} {...props} />
            {invalid
                ? <p className="text-xs text-destructive">{humanError(error)}</p>
                : hint && <p className="text-xs text-muted-foreground">{hint}</p>}
        </div>
    );
}

/** A date and local time, as Field: its label, our calendar & time selectors, its hint or error. */
export function DateTimeField({ label, name, hint, error, ...props }) {
    const invalid = error && error.param === name;
    return (
        <div className="grid min-w-0 content-start gap-1.5">
            <Label htmlFor={name}>{label}</Label>
            <DateTimePicker id={name} name={name} aria-invalid={invalid || undefined} {...props} />
            {invalid
                ? <p className="text-xs text-destructive">{humanError(error)}</p>
                : hint && <p className="text-xs text-muted-foreground">{hint}</p>}
        </div>
    );
}

/** A form-wide error, unless the field already shows it. */
export function FormError({ submission, fields = [] }) {
    // Brought into view each time: in a long form (a quiz) the button that failed is far below it.
    const shown = useRef(null);
    useEffect(() => shown.current?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }), [submission.error]);
    if (!submission.error || fields.includes(submission.error.param)) {
        return null;
    }
    return <div ref={shown}><ErrorAlert>{submission.message}</ErrorAlert></div>;
}

export const ErrorAlert = ({ children }) => (
    <Alert variant="destructive"><CircleAlert /><span>{children}</span></Alert>
);

export const Loading = ({ rows = 4 }) => (
    <div className="grid gap-3" role="status" aria-label={__('Loading')}>
        {Array.from({ length: rows }, (_, index) => <Skeleton key={index} className="h-12" />)}
    </div>
);

export const LoadError = ({ error, retry }) => (
    <Card className="flex flex-col items-start gap-3 p-6">
        <ErrorAlert>{humanError(error)}</ErrorAlert>
        <Button variant="outline" onClick={retry}>{__('Try again')}</Button>
    </Card>
);

export const EmptyState = ({ icon: Icon, title, children, action }) => (
    <Card className="flex flex-col items-center gap-2 px-6 py-12 text-center">
        {Icon && <Icon className="mb-1 size-7 text-muted-foreground" aria-hidden />}
        <h2 className="text-lg font-semibold">{title}</h2>
        {children && <p className="max-w-md text-sm text-muted-foreground">{children}</p>}
        {action && <div className="mt-3">{action}</div>}
    </Card>
);

export const Forbidden = () => (
    <EmptyState icon={ShieldOff} title={__('This screen is not available with your role')}>
        {__('Ask an administrator of your company if you need access.')}
    </EmptyState>
);

/** A confirmation before an action that cannot be taken back. */
export function ConfirmDialog({ trigger, title, description, confirm, onConfirm, requireText, destructive = true }) {
    const [open, setOpen] = useState(false);
    const [text, setText] = useState('');
    const submission = useSubmit(async () => {
        await onConfirm();
        setOpen(false);
    });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <span onClick={() => setOpen(true)} className="contents">{trigger}</span>
            <DialogContent title={title} description={description}>
                {requireText && (
                    <div className="grid gap-1.5">
                        <Label htmlFor="confirm-text">{__('Type “:text” to confirm', { text: requireText })}</Label>
                        <Input id="confirm-text" value={text} onChange={(event) => setText(event.target.value)} autoComplete="off" />
                    </div>
                )}
                <FormError submission={submission} />
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <DialogClose asChild><Button variant="outline">{__('Cancel')}</Button></DialogClose>
                    <Button
                        variant={destructive ? 'destructive' : 'default'}
                        busy={submission.busy}
                        disabled={requireText && text !== requireText}
                        onClick={() => submission.submit()}
                    >
                        {confirm}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}
