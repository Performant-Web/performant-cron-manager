// Labels open issues and PRs from outside the org `triage` (factory#259), so
// they stay off the board and agents treat them as data. Decides from the
// author alone (author_association and login), never from the text.
// Runs from the default branch (triage.yml), never on PR code.
// Usage: GH_TOKEN=... REPO=owner/name node .github/scripts/triage.mjs
export const TRUSTED_ASSOCIATIONS = [ 'OWNER', 'MEMBER', 'COLLABORATOR' ];
// Bots installed on the org report author_association NONE.
export const TRUSTED_BOTS = [ 'performant-agent[bot]', 'dependabot[bot]', 'github-actions[bot]' ];

export function trusted( item ) {
	return TRUSTED_ASSOCIATIONS.includes( item.author_association ) || TRUSTED_BOTS.includes( item.user?.login );
}

export function needsTriage( item ) {
	return ! trusted( item ) && ! ( item.labels ?? [] ).some( ( l ) => l.name === 'triage' );
}

async function main() {
	const { GH_TOKEN, REPO } = process.env;
	const api = ( path, init = {} ) =>
		fetch( `https://api.github.com/repos/${ REPO }${ path }`, {
			...init,
			headers: { authorization: `Bearer ${ GH_TOKEN }`, accept: 'application/vnd.github+json', 'x-github-api-version': '2022-11-28' },
		} ).then( async ( r ) => {
			if ( ! r.ok ) {
				throw new Error( `${ init.method ?? 'GET' } ${ path }: ${ r.status }` );
			}
			return r.json();
		} );
	let labelled = 0;
	for ( let page = 1; ; page++ ) {
		const items = await api( `/issues?state=open&per_page=100&page=${ page }` );
		for ( const item of items.filter( needsTriage ) ) {
			await api( `/issues/${ item.number }/labels`, { method: 'POST', body: JSON.stringify( { labels: [ 'triage' ] } ) } );
			console.log( `triage: #${ item.number } (${ item.pull_request ? 'PR' : 'issue' } by ${ item.user.login }, ${ item.author_association })` );
			labelled++;
		}
		if ( items.length < 100 ) {
			break;
		}
	}
	console.log( `${ labelled } item(s) labelled triage.` );
}

if ( import.meta.url === `file://${ process.argv[ 1 ] }` ) {
	main().catch( ( e ) => {
		console.error( `::error::${ e.message }. Re-run the triage workflow; if it fails again, check the token's issues and pull-requests write permission.` );
		process.exit( 1 );
	} );
}
