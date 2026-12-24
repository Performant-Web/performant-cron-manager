import { expect, type Locator } from '@wordpress/e2e-test-utils-playwright';

// #301: on a phone each body cell of a stacked table carries its column heading in data-colname
// (assets/table.js labelCells), and the CSS shows it above the cell. Every row is checked, in table
// order, not only the first: a row that a later change leaves unlabelled must still fail.
export async function expectEveryCellLabelled( table: Locator ): Promise<void> {
	const headings = await table.locator( 'thead th' ).allTextContents();
	const rows = table.locator( 'tbody tr' );
	await expect( rows.first() ).toBeVisible();
	const count = await rows.count();
	for ( let r = 0; r < count; r++ ) {
		// A row's first cell may be a <th> (Action Scheduler's status), so both count as cells.
		const cells = rows.nth( r ).locator( 'th, td' );
		await expect( cells ).toHaveCount( headings.length );
		for ( let c = 0; c < headings.length; c++ ) {
			await expect( cells.nth( c ) ).toHaveAttribute( 'data-colname', headings[ c ] );
		}
	}
}
