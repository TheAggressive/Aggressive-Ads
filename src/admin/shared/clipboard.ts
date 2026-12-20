/** Puts text on the clipboard, and says whether it got there. */

/**
 * False on an insecure origin, which has no clipboard, and when the browser
 * refuses. Whoever asked still has the text on screen to select.
 *
 * @param text What to copy.
 */
export async function copyText( text: string ): Promise< boolean > {
	try {
		await window.navigator.clipboard.writeText( text );

		return true;
	} catch {
		return false;
	}
}
