/**
 * What Gemini is told while someone speaks. A note cuts the answer it is making (« A message here will interrupt any
 * current model generation », reference of clientContent, 24/12/2026): it waits for the end of the turn, or for a while
 * without a word.
 *
 * @param {(notes: {text: string, answered: boolean}[]) => boolean} tell Sends them, in their order.
 */
export function heldNotes(tell, silence = 8000) {
    let held = [];
    let speaking = null;
    let cut = false;
    const speaks = () => {
        clearTimeout(speaking);
        speaking = setTimeout(quiet, silence);
    };
    function quiet() {
        clearTimeout(speaking);
        speaking = null;
        const notes = held;
        held = [];
        if (notes.some((note) => note.answered)) {
            speaks(); // The answer they ask for comes now.
        }
        return notes.length === 0 || tell(notes);
    }

    return {
        /** Someone speaks, or an answer is on its way. */
        speaks,
        /** Nobody does: the turn is over, or the model waits for a tool. */
        quiet,
        /** The creator speaks over the answer: the end of that turn is not a silence. */
        interrupted() {
            cut = true;
            speaks();
        },
        ends() {
            if (!cut) {
                quiet();
            }
            cut = false;
        },
        /** `now`: typed by the creator, who wants an answer, whatever is being said. */
        note(text, answered = false, now = false) {
            held.push({ text, answered });
            return speaking !== null && !now ? true : quiet();
        },
        stop() {
            clearTimeout(speaking);
            held = [];
        },
    };
}
