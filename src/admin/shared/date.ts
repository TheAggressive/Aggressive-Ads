/**
 * A Unix time as a day, or a dash when there is none.
 *
 * The month is a word. Three screens printed 1/3/2027, which is a day in March
 * to half of their readers, beside others that spelled the month out.
 *
 * @param at Seconds since 1970, or 0.
 */
export function day( at: number ): string {
	return at > 0
		? new Date( at * 1000 ).toLocaleDateString( undefined, {
				dateStyle: 'medium',
		  } )
		: '—';
}
