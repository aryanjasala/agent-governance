const { execFileSync } = require( 'child_process' );
const { test, expect, wp, wpEval, appPasswordClient, logInAs } = require( './utils' );
const { COMPOSE_DIR } = require( './utils/config' );

const SCREEN = '/wp-admin/tools.php?page=agent-governance';
const MCP_ADAPTER = 'https://github.com/WordPress/mcp-adapter/releases/download/v0.7.1/mcp-adapter.zip';
const READ_ONLY_MODE = 'https://github.com/aryanjasala/axle-read-only-mode/releases/download/v3.0.0/axle-read-only-mode.zip';

/** Options the suite starts each test without. */
const RESET_OPTIONS = [
	'agent_governance_settings',
	'agent_governance_rules',
	'agent_governance_outbox',
	'agent_governance_last_notified',
	'agent_governance_reminded',
	'agent_governance_webhook_status',
	'agent_governance_fixture_mail',
	'agent_governance_fixture_hooks',
];

/** Application passwords this suite made, removed again at the end. */
const madePasswords = new Set();

/** Whether a WP-CLI command succeeds. */
const succeeds = ( ...args ) => {
	try {
		wp( ...args );
		return true;
	} catch ( error ) {
		return false;
	}
};

/** Runs SQL and returns the rows as arrays of strings. */
const sql = ( query ) =>
	wp( 'db', 'query', query, '--skip-column-names' )
		.split( '\n' )
		.filter( Boolean )
		.map( ( line ) => line.split( '\t' ) );
const one = ( query ) => ( sql( query )[ 0 ] || [] )[ 0 ];
const option = ( name ) => {
	try {
		return JSON.parse( wp( 'option', 'get', name, '--format=json' ) );
	} catch ( error ) {
		return null;
	}
};
const post = ( id, field ) => wp( 'post', 'get', String( id ), `--field=${ field }` );
const newPost = ( title, extra = [] ) => Number( wp( 'post', 'create', `--post_title=${ title }`, '--post_status=publish', '--porcelain', ...extra ) );

/**
 * Creates an application password for admin and returns a REST client signed in with it, and only with it.
 *
 * @param {string} name Application password name.
 */
async function agent( name ) {
	const client = await appPasswordClient( 'admin', name );
	madePasswords.add( client.uuid );
	const call = ( method, route, data, query = '' ) => client.call( method, query ? `${ route }?${ query }` : route, data );

	return {
		uuid: client.uuid,
		identity: `app:${ client.uuid }`,
		context: client.context,
		call,
		ability: ( ability, input, method = 'POST' ) =>
			'GET' === method
				? call( 'GET', `/wp-abilities/v1/abilities/${ ability }/run`, null, Object.entries( input ).map( ( [ k, v ] ) => `input[${ k }]=${ encodeURIComponent( v ) }` ).join( '&' ) )
				: call( method, `/wp-abilities/v1/abilities/${ ability }/run`, { input } ),
	};
}

/**
 * A held request as the queue stores it: its status, the reason it was rejected and its result.
 *
 * @param {number} id Request ID.
 */
function request( id ) {
	const [ status, reason, result ] = sql( `SELECT status, reason, result FROM wp_agent_governance_requests WHERE id = ${ Number( id ) }` )[ 0 ] || [];

	return { status, reason, result: result && 'NULL' !== result ? JSON.parse( result ) : null };
}

/** Back to the defaults: no rules, not paused, no rate limit in the way. */
function reset() {
	for ( const name of RESET_OPTIONS ) {
		try {
			wp( 'option', 'delete', name );
		} catch ( error ) {
			// Not set.
		}
	}
	wp( 'agent-governance', 'settings', '--rate-limit=0' );
}

test.describe( 'Agent Governance', () => {
	test.beforeAll( () => {
		// The fixture: throwaway abilities, an email catcher, and application passwords over plain HTTP.
		wpEval( 'wp_mkdir_p( WPMU_PLUGIN_DIR ); copy( WP_PLUGIN_DIR . "/agent-governance/tests/e2e/fixtures/agent-governance-fixture.php", WPMU_PLUGIN_DIR . "/agent-governance-fixture.php" );' );
		wp( 'db', 'query', 'TRUNCATE TABLE wp_agent_governance_log' );
		wp( 'db', 'query', 'TRUNCATE TABLE wp_agent_governance_requests' );
	} );

	test.beforeEach( () => reset() );

	// Leave the site as the suite found it: no fixture, no application passwords, no settings, and the
	// approver capability on Administrator.
	test.afterAll( () => {
		for ( const name of RESET_OPTIONS ) {
			succeeds( 'option', 'delete', name );
		}
		for ( const uuid of madePasswords ) {
			succeeds( 'user', 'application-password', 'delete', 'admin', uuid );
		}
		madePasswords.clear();
		wpEval( '@unlink( WPMU_PLUGIN_DIR . "/agent-governance-fixture.php" );' );
		succeeds( 'cap', 'add', 'administrator', 'agent_governance_approve' );
	} );

	test( 'an admin running a destructive ability in the browser is not held', async ( { rest } ) => {
		const id = newPost( 'Mine to trash' );
		const requestsBefore = Number( one( 'SELECT COUNT(*) FROM wp_agent_governance_requests' ) );
		const logBefore = Number( one( 'SELECT COUNT(*) FROM wp_agent_governance_log' ) );

		// The cookie and a REST nonce, the way wp-admin and the other plugins' screens call abilities.
		const response = await rest( 'POST', '/wp-abilities/v1/abilities/agent-governance-fixture/trash-post/run', { input: { id } } );

		expect( response.status ).toBe( 200 );
		expect( response.body ).toEqual( { trashed: true } );
		expect( post( id, 'post_status' ) ).toBe( 'trash' );
		expect( Number( one( 'SELECT COUNT(*) FROM wp_agent_governance_requests' ) ) ).toBe( requestsBefore );
		expect( Number( one( 'SELECT COUNT(*) FROM wp_agent_governance_log' ) ) ).toBe( logBefore );
	} );

	test( 'a destructive ability is held, approved in wp-admin, and runs then', async ( { page } ) => {
		const bot = await agent( 'approval-bot' );
		const id = newPost( 'Spring sale' );

		const held = await bot.ability( 'agent-governance-fixture/trash-post', { id } );
		expect( held.status ).toBe( 202 );
		expect( held.body.code ).toBe( 'agent_governance_pending' );
		const requestId = held.body.data.request_id;
		expect( held.body.message ).toContain( `request #${ requestId }` );
		expect( held.body.message ).toContain( 'a person reviews it in wp-admin' );
		expect( held.body.data.poll ).toBeUndefined();

		// Nothing changed yet, the request waits, and the approver got an email.
		expect( post( id, 'post_status' ) ).toBe( 'publish' );
		expect( one( `SELECT status FROM wp_agent_governance_requests WHERE id = ${ requestId }` ) ).toBe( 'pending' );
		expect( one( `SELECT identity FROM wp_agent_governance_requests WHERE id = ${ requestId }` ) ).toBe( bot.identity );
		expect( option( 'agent_governance_fixture_mail' )[ 0 ].to ).toEqual( [ 'admin@example.com' ] );
		expect( option( 'agent_governance_fixture_mail' )[ 0 ].subject ).toContain( `Agent request #${ requestId } needs approval` );
		expect( request( requestId ).status ).toBe( 'pending' );

		// The approver sees the count in the toolbar, and no notice outside the plugin screen.
		await page.goto( '/wp-admin/' );
		await expect( page.locator( '#wp-admin-bar-agent-governance' ) ).toContainText( '1 agent request waiting' );
		await expect( page.locator( '#wpbody-content .notice' ).filter( { hasText: 'agent request' } ) ).toHaveCount( 0 );
		await page.setViewportSize( { width: 1280, height: 900 } );
		await page.goto( SCREEN );
		const menu = page.locator( '#adminmenu a[href="tools.php?page=agent-governance"]' );
		await expect( menu.locator( '.pending-count' ) ).toHaveText( '1' );
		await expect( menu ).toContainText( 'AI Agents' );
		// The label and the count fit on one line, like the other Tools items.
		const height = ( await menu.boundingBox() ).height;
		const single = ( await page.locator( '#menu-tools .wp-submenu a[href="tools.php"]' ).boundingBox() ).height;
		expect( height ).toBeLessThanOrEqual( single + 2 );
		await expect( page.locator( '.agent-governance-status-filter' ) ).toContainText( 'Waiting | Executed | Failed', { useInnerText: true } );
		const row = page.locator( `tr[data-request="${ requestId }"]` );
		await expect( row ).toContainText( 'Moves "Spring sale" to the trash.' );
		await expect( row ).toContainText( 'approval-bot (admin)' );
		await row.getByRole( 'link', { name: `#${ requestId }` } ).click();
		await expect( page.locator( '.agent-governance-diff' ) ).toContainText( 'publish' );
		await expect( page.locator( '.agent-governance-diff' ) ).toContainText( 'trash' );
		await expect( page.locator( '.agent-governance-json' ).first() ).toContainText( `"id": ${ id }` );

		await page.getByRole( 'button', { name: 'Approve and run' } ).click();
		await page.locator( '.axle-confirm' ).getByRole( 'button', { name: 'Approve and run' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Approved. The call ran.' );
		await expect( page.locator( '.agent-governance-request-title .agent-governance-badge' ) ).toHaveText( 'Executed' );
		await expect( page.locator( '.agent-governance-facts' ) ).toContainText( 'Application password' );
		await expect( page.locator( '.agent-governance-facts' ) ).not.toContainText( 'app-password' );
		await expect( page.locator( '.agent-governance-json' ).first() ).toHaveAttribute( 'dir', 'ltr' );

		// It ran as admin, the request has the result, and the log has both steps.
		expect( post( id, 'post_status' ) ).toBe( 'trash' );
		expect( one( `SELECT status FROM wp_agent_governance_requests WHERE id = ${ requestId }` ) ).toBe( 'executed' );
		expect( one( `SELECT decided_by FROM wp_agent_governance_requests WHERE id = ${ requestId }` ) ).toBe( '1' );
		expect( sql( `SELECT decision FROM wp_agent_governance_log WHERE request_id = ${ requestId } ORDER BY id` ).map( ( r ) => r[ 0 ] ) ).toEqual( [ 'held', 'executed' ] );

		expect( request( requestId ).result ).toEqual( { trashed: true } );
		await bot.context.dispose();
	} );

	test( 'an approver who may not install plugins cannot approve an agent installing one', async ( { browser } ) => {
		wp( 'agent-governance', 'add-rule', 'POST /wp/v2/plugins*', 'require_approval' );
		succeeds( 'user', 'delete', 'dana', '--yes', '--reassign=1' );
		wp( 'user', 'create', 'dana', 'dana@example.com', '--role=editor', '--user_pass=dana-pass-123' );
		wp( 'user', 'add-cap', 'dana', 'agent_governance_approve' );
		wp( 'user', 'add-cap', 'dana', 'activate_plugins' );
		const bot = await agent( 'installer-bot' );
		try {
			const held = await bot.call( 'POST', '/wp/v2/plugins', { slug: 'hello-dolly' } );
			expect( held.status ).toBe( 202 );
			const requestId = held.body.data.request_id;

			// The approved call would run as the agent's administrator, so the approver needs install_plugins.
			const { context, page } = await logInAs( browser, 'dana', 'dana-pass-123', { viewport: { width: 1280, height: 800 } } );
			await page.goto( `${ SCREEN }&tab=requests&agent_governance_request=${ requestId }` );
			await expect( page.locator( '.agent-governance-no-access' ) ).toBeVisible();
			await expect( page.getByRole( 'button', { name: 'Approve and run' } ) ).toHaveCount( 0 );
			await context.close();
			expect( one( `SELECT status FROM wp_agent_governance_requests WHERE id = ${ requestId }` ) ).toBe( 'pending' );

			// With install_plugins too, the same person may decide it.
			wp( 'user', 'add-cap', 'dana', 'install_plugins' );
			const second = await logInAs( browser, 'dana', 'dana-pass-123', { viewport: { width: 1280, height: 800 } } );
			await second.page.goto( `${ SCREEN }&tab=requests&agent_governance_request=${ requestId }` );
			await expect( second.page.getByRole( 'button', { name: 'Approve and run' } ) ).toBeVisible();
			await second.context.close();
			wp( 'agent-governance', 'reject', String( requestId ), '--reason=Test' );
		} finally {
			await bot.context.dispose();
			succeeds( 'user', 'delete', 'dana', '--yes', '--reassign=1' );
		}
	} );

	test( 'an agent switching this plugin off waits for a person, and a person in wp-admin is never held', async ( { rest } ) => {
		const bot = await agent( 'off-switch-bot' );
		const route = '/wp/v2/plugins/agent-governance/agent-governance';

		const held = await bot.call( 'POST', route, { status: 'inactive' } );
		expect( held.status ).toBe( 202 );
		expect( one( `SELECT reason FROM wp_agent_governance_log WHERE request_id = ${ held.body.data.request_id }` ) ).toBe( 'self' );
		expect( succeeds( 'plugin', 'is-active', 'agent-governance' ) ).toBe( true );
		wp( 'agent-governance', 'reject', String( held.body.data.request_id ), '--reason=Test' );
		await bot.context.dispose();

		// The admin's own request, with the login cookie, goes straight through.
		try {
			const off = await rest( 'POST', route, { status: 'inactive' } );
			expect( off.status ).toBe( 200 );
			expect( succeeds( 'plugin', 'is-active', 'agent-governance' ) ).toBe( false );
		} finally {
			wp( 'plugin', 'activate', 'agent-governance' );
		}
	} );

	test( 'an agent has no way to approve its own request, and a rejection keeps the reason', async ( { page } ) => {
		const bot = await agent( 'eager-bot' );
		const id = newPost( 'Keep me' );

		const held = await bot.call( 'DELETE', `/wp/v2/posts/${ id }` );
		expect( held.status ).toBe( 202 );
		const requestId = held.body.data.request_id;

		// The plugin registers no abilities and no REST routes an agent could call.
		const abilities = await bot.call( 'GET', '/wp-abilities/v1/abilities?per_page=100' );
		expect( abilities.status ).toBe( 200 );
		expect( abilities.body.map( ( a ) => a.name ).filter( ( name ) => name.startsWith( 'agent-governance/' ) ) ).toEqual( [] );
		expect( ( await bot.call( 'POST', '/wp-abilities/v1/abilities/agent-governance/decide-request/run', { input: { id: requestId, decision: 'approve' } } ) ).status ).toBe( 404 );
		expect( ( await bot.call( 'GET', '/' ) ).body.namespaces ).not.toContain( 'agent-governance/v1' );

		// wp-admin's own forms and actions do not take an application password.
		const ajax = await bot.context.post( '/wp-admin/admin-ajax.php', { form: { action: 'agent_governance_editor_decide', request_id: String( requestId ), decision: 'approve' } } );
		expect( ajax.status() ).toBe( 400 );
		const form = await bot.context.post( '/wp-admin/admin-post.php', { form: { action: 'agent_governance_decide', agent_governance_request: String( requestId ), agent_governance_decision: 'approve' }, maxRedirects: 0 } );
		expect( form.status() ).not.toBe( 200 );
		expect( one( `SELECT status FROM wp_agent_governance_requests WHERE id = ${ requestId }` ) ).toBe( 'pending' );
		expect( post( id, 'post_status' ) ).toBe( 'publish' );

		await page.goto( `${ SCREEN }&tab=requests&agent_governance_request=${ requestId }` );
		await expect( page.locator( '.agent-governance-summary' ) ).toHaveText( 'Moves the Post "Keep me" to the trash.' );
		await page.locator( '#agent-governance-reason' ).fill( 'This page is still linked from the menu.' );
		await page.getByRole( 'button', { name: 'Reject' } ).click();
		await page.locator( '.axle-confirm' ).getByRole( 'button', { name: 'Reject' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Rejected.' );

		expect( one( `SELECT status FROM wp_agent_governance_requests WHERE id = ${ requestId }` ) ).toBe( 'rejected' );
		expect( post( id, 'post_status' ) ).toBe( 'publish' );
		expect( request( requestId ) ).toMatchObject( { status: 'rejected', reason: 'This page is still linked from the menu.' } );
		await bot.context.dispose();
	} );

	test( 'a deny rule from the Policies screen returns 403 for that agent only', async ( { page } ) => {
		const bot = await agent( 'rule-bot' );
		const other = await agent( 'other-bot' );
		const id = newPost( 'Rename me' );

		await page.goto( `${ SCREEN }&tab=policies` );
		const row = page.locator( '.agent-governance-rule' ).last();
		await row.locator( 'select[name$="[scope]"]' ).selectOption( 'agent' );
		await row.locator( 'input[name$="[subject]"]' ).fill( bot.uuid );
		await row.locator( 'input[name$="[pattern]"]' ).fill( 'agent-governance-fixture/rename-*' );
		await row.locator( 'select[name$="[action]"]' ).selectOption( 'deny' );
		await page.getByRole( 'button', { name: 'Save policies' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Policies saved.' );

		const rules = option( 'agent_governance_rules' );
		expect( rules ).toHaveLength( 1 );
		expect( rules[ 0 ] ).toMatchObject( { scope: 'agent', subject: bot.uuid, pattern: 'agent-governance-fixture/rename-*', action: 'deny' } );

		const denied = await bot.ability( 'agent-governance-fixture/rename-post', { id, title: 'Renamed' } );
		expect( denied.status ).toBe( 403 );
		expect( denied.body.code ).toBe( 'agent_governance_denied' );
		expect( post( id, 'post_title' ) ).toBe( 'Rename me' );
		expect( one( `SELECT decision FROM wp_agent_governance_log WHERE identity = '${ bot.identity }' ORDER BY id DESC LIMIT 1` ) ).toBe( 'denied' );

		const allowed = await other.ability( 'agent-governance-fixture/rename-post', { id, title: 'Renamed by the other bot' } );
		expect( allowed.status ).toBe( 200 );
		expect( post( id, 'post_title' ) ).toBe( 'Renamed by the other bot' );

		// Removing the rule from WP-CLI lets the first agent through again.
		wp( 'agent-governance', 'delete-rule', rules[ 0 ].id );
		expect( ( await bot.ability( 'agent-governance-fixture/rename-post', { id, title: 'Back' } ) ).status ).toBe( 200 );
		await bot.context.dispose();
		await other.context.dispose();
	} );

	test( 'the pause refuses agent writes and keeps reads working', async ( { page } ) => {
		const bot = await agent( 'pause-bot' );
		const id = newPost( 'Paused post' );

		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Pause agent writes' } ).click();
		await page.locator( '.axle-confirm' ).getByRole( 'button', { name: 'Pause agent writes' } ).click();
		await expect( page.locator( '.agent-governance-paused' ) ).toContainText( 'Agent writes are paused.' );
		expect( option( 'agent_governance_settings' ).paused ).toBe( true );

		const write = await bot.call( 'POST', `/wp/v2/posts/${ id }`, { title: 'Changed while paused' } );
		expect( write.status ).toBe( 423 );
		expect( write.body.code ).toBe( 'agent_governance_paused' );
		expect( post( id, 'post_title' ) ).toBe( 'Paused post' );
		expect( ( await bot.call( 'GET', `/wp/v2/posts/${ id }` ) ).status ).toBe( 200 );
		expect( ( await bot.ability( 'agent-governance-fixture/read-post', { id }, 'GET' ) ).status ).toBe( 200 );

		await page.getByRole( 'button', { name: 'Resume agent writes' } ).click();
		await expect( page.locator( '.agent-governance-paused' ) ).toHaveCount( 0 );
		expect( option( 'agent_governance_settings' ).paused ).toBe( false );
		expect( ( await bot.call( 'POST', `/wp/v2/posts/${ id }`, { title: 'Changed after' } ) ).status ).toBe( 200 );
		expect( post( id, 'post_title' ) ).toBe( 'Changed after' );
		await bot.context.dispose();
	} );

	test( 'the rate limit answers 429 once an agent goes over it', async () => {
		const bot = await agent( 'busy-bot' );
		wp( 'agent-governance', 'settings', '--rate-limit=3' );

		const responses = [];
		for ( let i = 0; i < 4; i++ ) {
			responses.push( await bot.call( 'GET', '/wp/v2/types' ) );
		}

		expect( responses.map( ( r ) => r.status ) ).toEqual( [ 200, 200, 200, 429 ] );
		// Well-behaved clients know when to come back.
		const retry = Number( responses[ 3 ].headers[ 'retry-after' ] );
		expect( retry ).toBeGreaterThanOrEqual( 1 );
		expect( retry ).toBeLessThanOrEqual( 60 );
		expect( responses[ 3 ].body.data.retry_after ).toBe( retry );
		expect( one( `SELECT reason FROM wp_agent_governance_log WHERE identity = '${ bot.identity }' ORDER BY id DESC LIMIT 1` ) ).toBe( 'rate_limit' );
		await bot.context.dispose();
	} );

	test( 'rolling back a session restores the post an agent edited and trashes the one it made', async ( { page } ) => {
		const bot = await agent( 'rollback-bot' );
		const id = newPost( 'Original title', [ '--post_content=Original body' ] );

		expect( ( await bot.call( 'POST', `/wp/v2/posts/${ id }`, { title: 'Agent title', content: 'Agent body' } ) ).status ).toBe( 200 );
		const created = await bot.call( 'POST', '/wp/v2/posts', { title: 'Made by the agent', status: 'draft' } );
		expect( created.status ).toBe( 201 );
		expect( ( await bot.call( 'POST', '/wp/v2/settings', { description: 'Changed by the agent' } ) ).status ).toBe( 200 );
		expect( post( id, 'post_title' ) ).toBe( 'Agent title' );

		await page.goto( `${ SCREEN }&tab=sessions` );
		await page.locator( 'tr', { hasText: 'rollback-bot (admin)' } ).getByRole( 'link', { name: 'Review' } ).click();
		const plan = page.locator( '.agent-governance-plan' );
		await expect( plan ).toContainText( 'Restores the revision saved before the agent changed it' );
		await expect( plan ).toContainText( 'Created by the agent. Moves to the trash.' );
		await expect( plan.locator( '.agent-governance-other' ) ).toContainText( '/wp/v2/settings' );

		await page.getByRole( 'button', { name: 'Roll back session' } ).click();
		await page.locator( '.axle-confirm' ).getByRole( 'button', { name: 'Roll back session' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Restored 1, moved to the trash 1, failed 0.' );

		expect( post( id, 'post_title' ) ).toBe( 'Original title' );
		expect( post( id, 'post_content' ) ).toBe( 'Original body' );
		expect( post( created.body.id, 'post_status' ) ).toBe( 'trash' );
		expect( Number( one( `SELECT COUNT(*) FROM wp_agent_governance_log WHERE identity = '${ bot.identity }' AND rolled_back IS NOT NULL` ) ) ).toBe( 3 );
		await expect( page.getByRole( 'button', { name: 'Roll back session' } ) ).toHaveCount( 0 );
		await bot.context.dispose();
	} );

	test( 'the Activity tab lists every agent call and filters by outcome', async ( { page } ) => {
		const bot = await agent( 'activity-bot' );
		wp( 'agent-governance', 'add-rule', '/wp/v2/comments*', 'deny', '--scope=agent', `--subject=${ bot.uuid }` );
		await bot.call( 'GET', '/wp/v2/comments' );
		await bot.call( 'GET', '/wp/v2/types' );

		await page.goto( `${ SCREEN }&tab=activity` );
		await page.locator( '#agent-governance-identity' ).selectOption( bot.identity );
		await page.locator( '#agent-governance-decision' ).selectOption( 'denied' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();

		const rows = page.locator( '.agent-governance-activity tbody tr' );
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( '/wp/v2/comments' );
		await expect( rows.first() ).toContainText( 'Denied' );
		await expect( rows.first() ).toContainText( 'Application password' );
		await expect( rows.first() ).toContainText( 'Refused by a rule' );
		await expect( rows.first() ).not.toContainText( 'agent_governance_denied' );
		expect( Number( one( `SELECT COUNT(*) FROM wp_agent_governance_log WHERE identity = '${ bot.identity }'` ) ) ).toBe( 2 );
		expect( JSON.parse( wp( 'agent-governance', 'log', `--identity=${ bot.uuid }`, '--status=denied', '--format=json' ) ) ).toHaveLength( 1 );
		await bot.context.dispose();
	} );

	test( 'an ability with no preview of its own is described, and the approve advice goes once it is decided', async ( { page } ) => {
		const bot = await agent( 'note-bot' );
		const id = newPost( 'With a note', [ '--meta_input={"agent_governance_note":"keep"}' ] );

		const held = await bot.ability( 'agent-governance-fixture/forget-note', { id } );
		expect( held.status ).toBe( 202 );
		const requestId = held.body.data.request_id;
		expect( JSON.parse( wp( 'agent-governance', 'show', String( requestId ), '--format=json' ) ).dry_run.summary ).toBe( 'Runs "Forget a note": Removes the note saved on a post.' );

		await page.goto( SCREEN );
		await expect( page.locator( `tr[data-request="${ requestId }"]` ) ).toContainText( 'Runs "Forget a note": Removes the note saved on a post.' );
		await page.goto( `${ SCREEN }&tab=requests&agent_governance_request=${ requestId }` );
		await expect( page.locator( '.agent-governance-preview h3' ) ).toHaveText( 'What it would change' );
		await expect( page.locator( '.agent-governance-check-input' ) ).toHaveText( 'Check the input below before you approve it.' );

		wp( 'agent-governance', 'reject', String( requestId ), '--reason=Keep the note' );
		await page.reload();
		await expect( page.locator( '.agent-governance-request-title .agent-governance-badge' ) ).toHaveText( 'Rejected' );
		await expect( page.locator( '.agent-governance-preview h3' ) ).toHaveText( 'What it was asked to change' );
		await expect( page.locator( '.agent-governance-preview' ) ).not.toContainText( 'before you approve' );
		expect( wp( 'post', 'meta', 'get', String( id ), 'agent_governance_note' ) ).toBe( 'keep' );
		await bot.context.dispose();
	} );

	test( 'with the approver capability gone from every role, admins still approve and can give it back', async ( { page } ) => {
		const bot = await agent( 'orphan-bot' );
		const id = newPost( 'Orphaned approval' );
		const held = ( await bot.ability( 'agent-governance-fixture/trash-post', { id } ) ).body.data.request_id;

		// What a role clean-up such as Role Right-Sizer's "apply all" used to do.
		wp( 'cap', 'remove', 'administrator', 'agent_governance_approve' );
		expect( wpEval( 'echo get_role( "administrator" )->has_cap( "agent_governance_approve" ) ? "yes" : "no";' ) ).toBe( 'no' );

		await page.goto( `${ SCREEN }&tab=requests&agent_governance_request=${ held }` );
		await expect( page.locator( '.agent-governance-request-title' ) ).toContainText( `Request #${ held }` );
		await expect( page.locator( '.agent-governance-no-approver' ) ).toContainText( 'No role has the agent_governance_approve capability' );
		expect( JSON.parse( wpEval( 'echo wp_json_encode( ( new AryanX\\Axle\\AgentGovernance\\Health\\SiteHealth( new AryanX\\Axle\\AgentGovernance\\Settings(), new AryanX\\Axle\\AgentGovernance\\Requests() ) )->run() );' ) ).status ).toBe( 'critical' );

		await page.getByRole( 'button', { name: 'Approve and run' } ).click();
		await page.locator( '.axle-confirm' ).getByRole( 'button', { name: 'Approve and run' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Approved. The call ran.' );
		expect( post( id, 'post_status' ) ).toBe( 'trash' );

		await page.getByRole( 'button', { name: 'Give it back to Administrator' } ).click();
		await expect( page.locator( '.agent-governance-no-approver' ) ).toHaveCount( 0 );
		expect( wpEval( 'echo get_role( "administrator" )->has_cap( "agent_governance_approve" ) ? "yes" : "no";' ) ).toBe( 'yes' );
		await bot.context.dispose();
	} );

	test( 'deactivating takes the approver capability off every role, and activating gives it back', () => {
		wp( 'cap', 'add', 'author', 'agent_governance_approve' );

		wp( 'plugin', 'deactivate', 'agent-governance' );
		const has = ( role ) => wpEval( `echo get_role( "${ role }" )->has_cap( "agent_governance_approve" ) ? "yes" : "no";` );
		try {
			expect( has( 'administrator' ) ).toBe( 'no' );
			expect( has( 'editor' ) ).toBe( 'no' );
		} finally {
			wp( 'plugin', 'activate', 'agent-governance' );
		}

		expect( has( 'administrator' ) ).toBe( 'yes' );
		expect( has( 'editor' ) ).toBe( 'no' );
		// Tables and settings stay.
		expect( one( "SHOW TABLES LIKE 'wp_agent_governance_log'" ) ).toBe( 'wp_agent_governance_log' );
	} );

	test( 'the screens fit a phone: rule fields and log rows stack', async ( { page } ) => {
		const bot = await agent( 'phone-bot' );
		await bot.call( 'GET', '/wp/v2/types' );
		await page.setViewportSize( { width: 375, height: 800 } );

		await page.goto( `${ SCREEN }&tab=policies` );
		const rules = await page.locator( '.agent-governance-rules' ).boundingBox();
		expect( rules.x + rules.width ).toBeLessThanOrEqual( 375 );
		expect( ( await page.locator( '.agent-governance-rule input[name$="[pattern]"]' ).first().boundingBox() ).width ).toBeGreaterThan( 200 );

		for ( const tab of [ 'activity', 'sessions', 'requests' ] ) {
			await page.goto( `${ SCREEN }&tab=${ tab }` );
			// The approval queue is empty here, so it shows an empty state instead of a table.
			const table = await page.locator( '.agent-governance-table, .agent-governance-empty' ).first().boundingBox();
			expect( table.x + table.width, tab ).toBeLessThanOrEqual( 375 );
		}
		await bot.context.dispose();
	} );

	test( 'JS hooks change the confirmation and see new rule rows', async ( { page } ) => {
		await page.goto( `${ SCREEN }&tab=policies` );
		await page.evaluate( () => {
			window.wp.hooks.addFilter( 'agentGovernance.confirmMessage', 'e2e', ( message, action ) => `${ action }: are you sure?` );
			window.wp.hooks.addAction( 'agentGovernance.ruleAdded', 'e2e', ( row ) => {
				window.agentGovernanceRuleAdded = row.getAttribute( 'data-index' );
			} );
		} );

		await page.getByRole( 'button', { name: 'Add rule' } ).click();
		expect( await page.evaluate( () => window.agentGovernanceRuleAdded ) ).toBe( '1' );
		await expect( page.locator( '.agent-governance-rule' ) ).toHaveCount( 2 );

		await page.getByRole( 'button', { name: 'Pause agent writes' } ).click();
		await expect( page.locator( '.axle-confirm' ) ).toContainText( 'pause: are you sure?' );
		await page.locator( '.axle-confirm' ).getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( page.locator( '.axle-confirm' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'button', { name: 'Pause agent writes' } ) ).toBeFocused();
		expect( option( 'agent_governance_settings' ).paused ).toBe( false );
	} );

	test( 'Try this policy replays past calls, shows what would change and saves nothing', async ( { page } ) => {
		const bot = await agent( 'sim-bot' );
		const id = newPost( 'Replay me' );
		for ( let i = 0; i < 3; i++ ) {
			expect( ( await bot.ability( 'agent-governance-fixture/rename-post', { id, title: `Replay ${ i }` } ) ).status ).toBe( 200 );
		}

		await page.goto( `${ SCREEN }&tab=policies` );
		const row = page.locator( '.agent-governance-rule' ).last();
		await row.locator( 'select[name$="[scope]"]' ).selectOption( 'default' );
		await row.locator( 'input[name$="[pattern]"]' ).fill( 'agent-governance-fixture/rename-*' );
		await row.locator( 'select[name$="[action]"]' ).selectOption( 'require_approval' );
		await page.getByRole( 'button', { name: 'Try this policy' } ).click();

		const result = page.locator( '#agent-governance-try-result' );
		await expect( result ).toContainText( 'Nothing was saved.' );
		await expect( result ).toContainText( 'calls that ran would have waited for approval.' );
		await expect( result.locator( '.agent-governance-try-table' ) ).toContainText( 'sim-bot' );
		await expect( result.locator( '.agent-governance-try-examples' ).first() ).toContainText( 'agent-governance-fixture/rename-post' );
		// The form keeps the draft, so Save policies would save exactly what was tried.
		await expect( page.locator( '.agent-governance-rule' ).first().locator( 'input[name$="[pattern]"]' ) ).toHaveValue( 'agent-governance-fixture/rename-*' );
		expect( option( 'agent_governance_rules' ) ).toBeNull();

		await bot.context.dispose();
	} );

	test( 'WP-CLI replays a policy against the log', async () => {
		const bot = await agent( 'sim-cli-bot' );
		const id = newPost( 'Replay CLI' );
		wp( 'agent-governance', 'add-rule', 'agent-governance-fixture/rename-*', 'deny', '--scope=agent', `--subject=${ bot.uuid }` );
		const ruleId = JSON.parse( wp( 'agent-governance', 'rules', '--format=json' ) )[ 0 ].id;
		expect( ( await bot.ability( 'agent-governance-fixture/rename-post', { id, title: 'Nope' } ) ).status ).toBe( 403 );

		const cli = JSON.parse( wp( 'agent-governance', 'simulate', `--without-rule=${ ruleId }`, '--days=7', '--format=json' ) );
		const agentRow = cli.agents.find( ( a ) => a.identity === bot.identity );
		expect( agentRow.changes[ 0 ] ).toMatchObject( { from: 'deny', to: 'allow', count: 1 } );
		expect( agentRow.changes[ 0 ].examples[ 0 ].call ).toContain( 'agent-governance-fixture/rename-post' );
		expect( option( 'agent_governance_rules' ) ).toHaveLength( 1 );
		await bot.context.dispose();
	} );

	test( 'five approvals suggest an allow rule, accepted with a notice that can undo it', async ( { page } ) => {
		const bot = await agent( 'suggest-bot' );
		for ( let i = 0; i < 5; i++ ) {
			const id = newPost( `Suggest ${ i }` );
			const held = await bot.ability( 'agent-governance-fixture/trash-post', { id } );
			wp( 'agent-governance', 'approve', String( held.body.data.request_id ), '--user=admin' );
		}
		const id = newPost( 'Suggest last' );
		await bot.ability( 'agent-governance-fixture/trash-post', { id } );

		await page.goto( SCREEN );
		const card = page.locator( '.agent-governance-suggestion', { hasText: 'suggest-bot' } );
		await expect( card ).toContainText( 'You approved' );
		await expect( card ).toContainText( 'agent-governance-fixture/trash-post' );
		await expect( card ).toContainText( 'held calls run at once' );
		expect( option( 'agent_governance_rules' ) ).toBeNull();

		await card.getByRole( 'button', { name: 'Always allow it' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Rule added.' );
		expect( option( 'agent_governance_rules' )[ 0 ] ).toMatchObject( { scope: 'agent', subject: bot.uuid, pattern: 'agent-governance-fixture/trash-post', action: 'allow' } );
		const next = newPost( 'Runs now' );
		expect( ( await bot.ability( 'agent-governance-fixture/trash-post', { id: next } ) ).status ).toBe( 200 );

		await page.locator( '.notice-success' ).getByRole( 'link', { name: 'Undo' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Rule removed.' );
		expect( option( 'agent_governance_rules' ) ).toEqual( [] );
		await bot.context.dispose();
	} );

	test( 'an approver who cannot edit the post sees no preview and cannot decide', async ( { browser } ) => {
		succeeds( 'user', 'create', 'checker', 'checker@example.com', '--role=author', '--user_pass=checker-pass-123' );
		wp( 'cap', 'add', 'author', 'agent_governance_approve' );
		try {
			const bot = await agent( 'object-bot' );
			const id = newPost( 'Admin only post' );
			const held = await bot.call( 'DELETE', `/wp/v2/posts/${ id }` );
			expect( held.status ).toBe( 202 );
			const requestId = held.body.data.request_id;

			const { context, page } = await logInAs( browser, 'checker', 'checker-pass-123' );
			await page.goto( `${ SCREEN }&tab=requests&agent_governance_request=${ requestId }` );
			await expect( page.locator( '.agent-governance-no-access' ) ).toContainText( 'not allowed to open' );
			await expect( page.locator( '.agent-governance-preview' ) ).toHaveCount( 0 );
			await expect( page.locator( '.agent-governance-decide' ) ).toHaveCount( 0 );
			await expect( page.locator( 'body' ) ).not.toContainText( 'Admin only post' );
			await context.close();

			expect( one( `SELECT status FROM wp_agent_governance_requests WHERE id = ${ requestId }` ) ).toBe( 'pending' );
			await bot.context.dispose();
		} finally {
			succeeds( 'cap', 'remove', 'author', 'agent_governance_approve' );
			succeeds( 'user', 'delete', 'checker', '--yes' );
		}
	} );

	test( 'a session downloads as signed evidence that fails once edited', async ( { page } ) => {
		const bot = await agent( 'evidence-bot' );
		const id = newPost( 'Evidence post' );
		const held = await bot.ability( 'agent-governance-fixture/trash-post', { id } );
		wp( 'agent-governance', 'approve', String( held.body.data.request_id ), '--user=admin' );
		const session = one( `SELECT session FROM wp_agent_governance_log WHERE identity = '${ bot.identity }' ORDER BY id DESC LIMIT 1` );

		// The command prints to standard output and writes no file itself.
		expect( succeeds( 'agent-governance', 'evidence', session, '--file=/tmp/agent-governance-evidence.json' ) ).toBe( false );
		const text = wp( 'agent-governance', 'evidence', session );
		const file = JSON.parse( text );
		expect( file.payload.calls.some( ( c ) => c.request && 'admin' === c.request.approver ) ).toBe( true );
		const check = ( data ) => wpEval( `echo AryanX\\Axle\\AgentGovernance\\Evidence::verify( json_decode( base64_decode( '${ Buffer.from( JSON.stringify( data ) ).toString( 'base64' ) }' ), true ) ) ? 'ok' : 'bad';` );
		expect( check( file ) ).toBe( 'ok' );
		file.payload.calls[ 0 ].decision = 'allowed-but-edited';
		expect( check( file ) ).toBe( 'bad' );

		await page.goto( `${ SCREEN }&tab=sessions&agent_governance_session=${ encodeURIComponent( session ) }` );
		const [ download ] = await Promise.all( [ page.waitForEvent( 'download' ), page.getByRole( 'button', { name: 'Download signed evidence' } ).click() ] );
		expect( download.suggestedFilename() ).toMatch( /^agent-session-evidence-.*\.json$/ );
		await bot.context.dispose();
	} );

	test( 'the admin bar and tab title count waiting requests, and the plugin row links to the screen', async ( { page } ) => {
		const bot = await agent( 'bar-bot' );
		await bot.ability( 'agent-governance-fixture/trash-post', { id: newPost( 'Bar post' ) } );

		await page.goto( '/wp-admin/index.php' );
		await expect( page.locator( '#wp-admin-bar-agent-governance' ) ).toContainText( 'waiting' );
		await page.goto( SCREEN );
		await expect.poll( () => page.title() ).toMatch( /^\(\d+\) / );

		await page.goto( '/wp-admin/plugins.php' );
		await expect( page.locator( 'tr[data-slug="agent-governance"] .row-actions, tr[data-slug="agent-governance"] .plugin-title ~ *' ).first() ).toBeVisible();
		await expect( page.locator( 'tr[data-slug="agent-governance"] a[href*="page=agent-governance"]' ).first() ).toBeVisible();
		await bot.context.dispose();
	} );

	test( 'WP-CLI lists, shows, rejects, approves and expires held requests', async () => {
		const bot = await agent( 'cli-bot' );
		const a = newPost( 'CLI one' );
		const b = newPost( 'CLI two' );
		const c = newPost( 'CLI three' );
		const first = ( await bot.ability( 'agent-governance-fixture/trash-post', { id: a } ) ).body.data.request_id;
		const second = ( await bot.ability( 'agent-governance-fixture/trash-post', { id: b } ) ).body.data.request_id;
		const third = ( await bot.ability( 'agent-governance-fixture/trash-post', { id: c } ) ).body.data.request_id;

		const pending = JSON.parse( wp( 'agent-governance', 'pending', '--format=json' ) ).map( ( r ) => r.id );
		expect( pending ).toEqual( expect.arrayContaining( [ first, second, third ] ) );
		expect( wp( 'agent-governance', 'show', String( first ), '--format=json' ) ).toContain( 'Moves \\"CLI one\\" to the trash.' );

		wp( 'agent-governance', 'reject', String( first ), '--reason=Not today' );
		wp( 'agent-governance', 'approve', String( second ), '--user=admin' );
		expect( one( `SELECT CONCAT(status, '|', reason) FROM wp_agent_governance_requests WHERE id = ${ first }` ) ).toBe( 'rejected|Not today' );
		expect( one( `SELECT status FROM wp_agent_governance_requests WHERE id = ${ second }` ) ).toBe( 'executed' );
		expect( post( a, 'post_status' ) ).toBe( 'publish' );
		expect( post( b, 'post_status' ) ).toBe( 'trash' );

		// A request nobody decides expires after a day.
		wp( 'db', 'query', `UPDATE wp_agent_governance_requests SET created = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY) WHERE id = ${ third }` );
		wp( 'agent-governance', 'cleanup' );
		expect( one( `SELECT status FROM wp_agent_governance_requests WHERE id = ${ third }` ) ).toBe( 'expired' );
		expect( post( c, 'post_status' ) ).toBe( 'publish' );
		await bot.context.dispose();
	} );

	test( 'privacy export lists a user’s agent calls and erase keeps them without personal data', async () => {
		const bot = await agent( 'privacy-bot' );
		await bot.call( 'GET', '/wp/v2/types' );

		const exported = JSON.parse( wpEval( 'echo wp_json_encode( call_user_func( apply_filters( "wp_privacy_personal_data_exporters", array() )["agent-governance"]["callback"], "admin@example.com", 1 ) );' ) );
		expect( exported.data.some( ( item ) => item.data.some( ( field ) => field.value === 'GET /wp/v2/types' ) ) ).toBe( true );

		const erased = JSON.parse( wpEval( 'echo wp_json_encode( call_user_func( apply_filters( "wp_privacy_personal_data_erasers", array() )["agent-governance"]["callback"], "admin@example.com", 1 ) );' ) );
		expect( erased.items_retained ).toBe( true );
		expect( Number( one( 'SELECT COUNT(*) FROM wp_agent_governance_log WHERE user_id = 1' ) ) ).toBe( 0 );
		expect( Number( one( `SELECT COUNT(*) FROM wp_agent_governance_log WHERE identity = '${ bot.identity }' AND ip = '' AND input IS NULL` ) ) ).toBeGreaterThan( 0 );
		await bot.context.dispose();
	} );

	test.describe( 'telling approvers', () => {
		const HOOK = 'https://hooks.example.test/approvals';
		const mails = () => option( 'agent_governance_fixture_mail' ) || [];
		const hooks = () => ( option( 'agent_governance_fixture_hooks' ) || [] ).map( ( hook ) => ( { url: hook.url, body: JSON.parse( hook.body ) } ) );

		test.afterEach( () => {
			succeeds( 'user', 'meta', 'delete', 'admin', 'agent_governance_notify' );
		} );

		test( 'the webhook gets the waiting request with its dry-run summary, never a secret, and a way to open it', async () => {
			const bot = await agent( 'hook-bot' );
			wp( 'agent-governance', 'settings', `--webhook-url=${ HOOK }`, '--user=admin' );
			const id = newPost( 'Webhook post' );

			const held = await bot.ability( 'agent-governance-fixture/trash-post', { id } );
			expect( held.status ).toBe( 202 );
			const requestId = held.body.data.request_id;

			const sent = hooks();
			expect( sent ).toHaveLength( 1 );
			expect( sent[ 0 ].url ).toBe( HOOK );
			expect( sent[ 0 ].body.event ).toBe( 'requests_held' );
			expect( sent[ 0 ].body.requests[ 0 ] ).toMatchObject( { id: requestId, summary: 'Moves "Webhook post" to the trash.', method: 'POST' } );
			expect( sent[ 0 ].body.requests[ 0 ].review_url ).toContain( `request=${ requestId }` );
			expect( post( id, 'post_status' ) ).toBe( 'publish' );
			expect( option( 'agent_governance_webhook_status' ).ok ).toBe( true );
			await bot.context.dispose();
		} );

		test( 'the Slack format has text and blocks', async () => {
			const bot = await agent( 'slack-bot' );
			wp( 'agent-governance', 'settings', `--webhook-url=${ HOOK }`, '--webhook-format=slack', '--user=admin' );

			await bot.ability( 'agent-governance-fixture/trash-post', { id: newPost( 'Slack post' ) } );

			const [ sent ] = hooks();
			expect( sent.body.text ).toContain( 'needs approval' );
			expect( sent.body.blocks[ 1 ].text.text ).toContain( 'Moves "Slack post" to the trash.' );
			await bot.context.dispose();
		} );

		test( 'a webhook that fails is reported, and email still goes out', async ( { page } ) => {
			const bot = await agent( 'failing-bot' );
			wp( 'agent-governance', 'settings', `--webhook-url=${ HOOK }/fail`, '--user=admin' );

			await bot.ability( 'agent-governance-fixture/trash-post', { id: newPost( 'Failing hook post' ) } );

			expect( mails() ).toHaveLength( 1 );
			expect( option( 'agent_governance_webhook_status' ) ).toMatchObject( { ok: false } );
			await page.goto( `${ SCREEN }&tab=policies` );
			await expect( page.locator( '#agent-governance-webhook' ).locator( 'xpath=ancestor::td' ) ).toContainText( 'Failed' );
			await expect( page.locator( '#agent-governance-webhook' ).locator( 'xpath=ancestor::td' ) ).toContainText( 'HTTP 500' );
			await bot.context.dispose();
		} );

		test( 'the Policies screen saves the webhook, groups, reminders, and sends a test', async ( { page } ) => {
			await page.goto( `${ SCREEN }&tab=policies` );
			await page.locator( '#agent-governance-webhook' ).fill( HOOK );
			await page.locator( 'select[name="agent_governance_webhook_format"]' ).selectOption( 'slack' );
			await page.locator( '#agent-governance-batch' ).fill( '10' );
			await page.locator( '#agent-governance-reminder' ).fill( '6' );
			await page.getByRole( 'button', { name: 'Save and send a test' } ).click();

			await expect( page.locator( '.agent-governance-message' ) ).toContainText( 'The test message was delivered.' );
			expect( option( 'agent_governance_settings' ) ).toMatchObject( { webhook_url: HOOK, webhook_format: 'slack', webhook_by: 1, batch_minutes: 10, reminder_hours: 6 } );
			expect( hooks()[ 0 ].body.text ).toContain( 'needs approval' );
			expect( JSON.stringify( hooks()[ 0 ].body ) ).toContain( 'Nothing is waiting' );
			await expect( page.locator( '#agent-governance-webhook' ).locator( 'xpath=ancestor::td' ) ).toContainText( 'Delivered' );

			// Enter saves; it does not send a test.
			const before = hooks().length;
			await page.locator( '#agent-governance-batch' ).fill( '5' );
			await page.locator( '#agent-governance-batch' ).press( 'Enter' );
			await expect( page.locator( '.agent-governance-message' ) ).toContainText( 'Policies saved.' );
			expect( hooks() ).toHaveLength( before );

			// An empty address turns it off.
			await page.locator( '#agent-governance-webhook' ).fill( '' );
			await page.getByRole( 'button', { name: 'Save policies' } ).click();
			expect( option( 'agent_governance_settings' ).webhook_url ).toBe( '' );
		} );

		test( 'a burst goes out as one message after the first one', async () => {
			const bot = await agent( 'burst-bot' );
			wp( 'agent-governance', 'settings', `--webhook-url=${ HOOK }`, '--user=admin' );
			const ids = [ newPost( 'Burst one' ), newPost( 'Burst two' ), newPost( 'Burst three' ) ];

			const requestIds = [];
			for ( const id of ids ) {
				requestIds.push( ( await bot.ability( 'agent-governance-fixture/trash-post', { id } ) ).body.data.request_id );
			}

			// The first went out at once. The other two wait.
			expect( mails() ).toHaveLength( 1 );
			expect( hooks() ).toHaveLength( 1 );
			expect( option( 'agent_governance_outbox' ) ).toEqual( requestIds.slice( 1 ) );
			expect( wp( 'cron', 'event', 'list', '--format=csv' ) ).toContain( 'agent_governance_flush_notifications' );

			wp( 'cron', 'event', 'run', 'agent_governance_flush_notifications' );

			expect( mails() ).toHaveLength( 2 );
			expect( mails()[ 1 ].subject ).toContain( '2 agent requests need approval' );
			expect( mails()[ 1 ].message ).toContain( `Request #${ requestIds[ 1 ] }` );
			expect( mails()[ 1 ].message ).toContain( `Request #${ requestIds[ 2 ] }` );
			expect( mails()[ 1 ].message ).toContain( 'Nothing is approved from this email' );
			expect( hooks() ).toHaveLength( 2 );
			expect( hooks()[ 1 ].body.count ).toBe( 2 );
			expect( option( 'agent_governance_outbox' ) ).toBeNull();
			await bot.context.dispose();
		} );

		test( 'a request decided while it waited is left out of the burst message', async () => {
			const bot = await agent( 'decided-bot' );
			const requestIds = [];
			for ( const title of [ 'Decided one', 'Decided two', 'Decided three' ] ) {
				requestIds.push( ( await bot.ability( 'agent-governance-fixture/trash-post', { id: newPost( title ) } ) ).body.data.request_id );
			}
			wp( 'agent-governance', 'reject', String( requestIds[ 1 ] ), '--reason=No' );

			wp( 'cron', 'event', 'run', 'agent_governance_flush_notifications' );

			expect( mails() ).toHaveLength( 2 );
			expect( mails()[ 1 ].subject ).toContain( `Agent request #${ requestIds[ 2 ] } needs approval` );
			await bot.context.dispose();
		} );

		test( 'a request close to expiring gets one reminder', async () => {
			const bot = await agent( 'reminder-bot' );
			const requestId = ( await bot.ability( 'agent-governance-fixture/trash-post', { id: newPost( 'About to expire' ) } ) ).body.data.request_id;
			const fresh = mails().length;

			// Too early: nothing yet.
			wp( 'agent-governance', 'remind' );
			expect( mails() ).toHaveLength( fresh );

			wp( 'db', 'query', `UPDATE wp_agent_governance_requests SET created = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 21 HOUR) WHERE id = ${ requestId }` );
			wp( 'agent-governance', 'remind' );
			expect( mails() ).toHaveLength( fresh + 1 );
			expect( mails()[ fresh ].subject ).toContain( 'Reminder' );
			expect( mails()[ fresh ].message ).toContain( `Request #${ requestId }` );
			expect( Object.keys( option( 'agent_governance_reminded' ) ) ).toContain( String( requestId ) );

			// Once only.
			wp( 'agent-governance', 'remind' );
			expect( mails() ).toHaveLength( fresh + 1 );
			await bot.context.dispose();
		} );

		test( 'a person turns their own email and reminders off on their profile', async ( { page } ) => {
			await page.goto( '/wp-admin/profile.php' );
			await expect( page.locator( '#agent-governance-notifications' ) ).toBeVisible();
			await page.getByLabel( 'Email me when an agent call is held for approval' ).uncheck();
			await page.getByLabel( 'Email me before a waiting request expires' ).uncheck();
			await page.getByRole( 'button', { name: 'Update Profile' } ).click();
			await expect( page.locator( '#message' ) ).toContainText( 'Profile updated.' );
			expect( JSON.parse( wp( 'user', 'meta', 'get', 'admin', 'agent_governance_notify', '--format=json' ) ) ).toEqual( { email: false, reminder: false, notice: true } );
			await expect( page.getByLabel( 'Email me when an agent call is held for approval' ) ).not.toBeChecked();

			const bot = await agent( 'quiet-bot' );
			const requestId = ( await bot.ability( 'agent-governance-fixture/trash-post', { id: newPost( 'Quiet post' ) } ) ).body.data.request_id;
			expect( mails() ).toHaveLength( 0 );

			wp( 'db', 'query', `UPDATE wp_agent_governance_requests SET created = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 21 HOUR) WHERE id = ${ requestId }` );
			wp( 'agent-governance', 'remind' );
			expect( mails() ).toHaveLength( 0 );

			// Still there for them to decide in wp-admin.
			await page.goto( `${ SCREEN }&tab=requests&agent_governance_request=${ requestId }` );
			await expect( page.getByRole( 'button', { name: 'Approve and run' } ) ).toBeVisible();
			await bot.context.dispose();
		} );

		test( 'WP-CLI shows and changes the settings', async () => {
			wp( 'agent-governance', 'notify-user', 'admin', '--reminder=off' );
			expect( JSON.parse( wp( 'agent-governance', 'notify-user', 'admin', '--format=json' ) )[ 0 ] ).toMatchObject( { reminder: 'off', email: 'on' } );
			wp( 'agent-governance', 'settings', '--batch-minutes=2', '--reminder-hours=3' );
			expect( option( 'agent_governance_settings' ) ).toMatchObject( { batch_minutes: 2, reminder_hours: 3 } );
			expect( succeeds( 'agent-governance', 'settings', '--webhook-format=xml' ) ).toBe( false );
			expect( succeeds( 'agent-governance', 'notify-test' ) ).toBe( false );

			expect( JSON.parse( wp( 'agent-governance', 'notify-user', 'admin', '--format=json' ) )[ 0 ] ).toMatchObject( { email: 'on', reminder: 'off', notice: 'on' } );
			expect( option( 'agent_governance_settings' ) ).toMatchObject( { webhook_url: '' } );
		} );

		test( 'an approver who cannot open the post is not emailed about it', async () => {
			succeeds( 'user', 'create', 'outsider', 'outsider@example.com', '--role=author', '--user_pass=outsider-pass-123' );
			wp( 'cap', 'add', 'author', 'agent_governance_approve' );
			try {
				const bot = await agent( 'private-bot' );
				await bot.call( 'DELETE', `/wp/v2/posts/${ newPost( 'Not for the author' ) }` );

				const to = mails().flatMap( ( mail ) => mail.to );
				expect( to ).toContain( 'admin@example.com' );
				expect( to ).not.toContain( 'outsider@example.com' );
				await bot.context.dispose();
			} finally {
				succeeds( 'cap', 'remove', 'author', 'agent_governance_approve' );
				succeeds( 'user', 'delete', 'outsider', '--yes' );
			}
		} );

		test( 'the tab title count follows the queue without a reload', async ( { page } ) => {
			const bot = await agent( 'tab-bot' );
			await bot.ability( 'agent-governance-fixture/trash-post', { id: newPost( 'Tab one' ) } );
			await page.goto( `${ SCREEN }&tab=requests` );
			await expect.poll( () => page.title() ).toMatch( /^\(\d+\) / );
			const count = () => page.title().then( ( title ) => Number( ( title.match( /^\((\d+)\)/ ) || [] )[ 1 ] ) );
			const before = await count();

			await bot.ability( 'agent-governance-fixture/trash-post', { id: newPost( 'Tab two' ) } );
			await page.evaluate( () => window.wp.heartbeat.connectNow() );
			await expect.poll( count ).toBe( before + 1 );
			await bot.context.dispose();
		} );
	} );

	test.describe( 'through the MCP adapter', () => {
		let installed = false;
		let wasInstalled = false;
		let wasActive = false;

		test.beforeAll( () => {
			// Use the adapter the site already has, or a known version, and put things back after.
			wasInstalled = succeeds( 'plugin', 'is-installed', 'mcp-adapter' );
			wasActive = wasInstalled && succeeds( 'plugin', 'is-active', 'mcp-adapter' );
			installed = wasInstalled ? succeeds( 'plugin', 'activate', 'mcp-adapter' ) : succeeds( 'plugin', 'install', MCP_ADAPTER, '--activate' );
		} );

		test.afterAll( () => {
			if ( ! wasActive ) {
				succeeds( 'plugin', 'deactivate', 'mcp-adapter' );
			}
			if ( ! wasInstalled ) {
				succeeds( 'plugin', 'delete', 'mcp-adapter' );
			}
		} );

		test( 'a destructive ability called over MCP HTTP is held, with the MCP session', async () => {
			test.skip( ! installed, 'The MCP adapter could not be downloaded.' );
			const bot = await agent( 'mcp-bot' );
			const id = newPost( 'MCP target' );
			const route = '/mcp/mcp-adapter-default-server';
			const rpc = async ( body, session ) => {
				const response = await bot.context.post( `/index.php?rest_route=${ encodeURIComponent( route ) }`, {
					headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', ...( session ? { 'Mcp-Session-Id': session, 'Mcp-Protocol-Version': '2025-06-18' } : {} ) },
					data: JSON.stringify( body ),
				} );
				return { headers: response.headers(), body: await response.json().catch( () => null ) };
			};

			const init = await rpc( { jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'e2e', version: '1' } } } );
			const session = init.headers[ 'mcp-session-id' ];
			expect( session ).toBeTruthy();
			await rpc( { jsonrpc: '2.0', method: 'notifications/initialized' }, session );

			const called = await rpc( { jsonrpc: '2.0', id: 2, method: 'tools/call', params: { name: 'mcp-adapter-execute-ability', arguments: { ability_name: 'agent-governance-fixture/trash-post', parameters: { id } } } }, session );
			const text = called.body.result.content[ 0 ].text;
			expect( text ).toMatch( /request #\d+/ );
			const requestId = Number( text.match( /request #(\d+)/ )[ 1 ] );

			expect( sql( `SELECT via, session, status FROM wp_agent_governance_requests WHERE id = ${ requestId }` )[ 0 ] ).toEqual( [ 'mcp', `mcp:${ session }`, 'pending' ] );
			expect( post( id, 'post_status' ) ).toBe( 'publish' );

			// MCP offers no ability of this plugin, so there is nothing to approve with.
			const self = await rpc( { jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: 'mcp-adapter-execute-ability', arguments: { ability_name: 'agent-governance/decide-request', parameters: { id: requestId, decision: 'approve' } } } }, session );
			expect( JSON.stringify( self.body ) ).not.toContain( '"status":"executed"' );
			expect( one( `SELECT status FROM wp_agent_governance_requests WHERE id = ${ requestId }` ) ).toBe( 'pending' );
			expect( post( id, 'post_status' ) ).toBe( 'publish' );
			await bot.context.dispose();
		} );

		test( 'a destructive ability called over MCP STDIO is held for the user', async () => {
			test.skip( ! installed, 'The MCP adapter could not be downloaded.' );
			const id = newPost( 'STDIO target' );
			const input = [
				{ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'e2e', version: '1' } } },
				{ jsonrpc: '2.0', method: 'notifications/initialized' },
				{ jsonrpc: '2.0', id: 2, method: 'tools/call', params: { name: 'mcp-adapter-execute-ability', arguments: { ability_name: 'agent-governance-fixture/trash-post', parameters: { id } } } },
			]
				.map( ( line ) => JSON.stringify( line ) )
				.join( '\n' );

			const output = execFileSync( 'docker', [ 'compose', 'exec', '-T', 'cli', 'wp', 'mcp-adapter', 'serve', '--server=mcp-adapter-default-server', '--user=admin' ], { cwd: COMPOSE_DIR, input: input + '\n', encoding: 'utf8', stdio: [ 'pipe', 'pipe', 'pipe' ] } );

			expect( output ).toMatch( /request #\d+/ );
			const requestId = Number( output.match( /request #(\d+)/ )[ 1 ] );
			expect( sql( `SELECT identity, via, target FROM wp_agent_governance_requests WHERE id = ${ requestId }` )[ 0 ] ).toEqual( [ 'user:1', 'mcp', 'agent-governance-fixture/trash-post' ] );
			expect( post( id, 'post_status' ) ).toBe( 'publish' );
		} );
	} );

	test.describe( 'with Axle Read-Only Mode', () => {
		let installed = false;
		let wasInstalled = false;
		let wasActive = false;

		test.beforeAll( () => {
			wasInstalled = succeeds( 'plugin', 'is-installed', 'axle-read-only-mode' );
			wasActive = wasInstalled && succeeds( 'plugin', 'is-active', 'axle-read-only-mode' );
			installed = wasInstalled ? succeeds( 'plugin', 'activate', 'axle-read-only-mode' ) : succeeds( 'plugin', 'install', READ_ONLY_MODE, '--activate' );
		} );

		test.afterAll( () => {
			succeeds( 'axle-read-only-mode', 'off' );
			if ( ! wasActive ) {
				succeeds( 'plugin', 'deactivate', 'axle-read-only-mode' );
			}
			// Only remove what this suite downloaded; a mounted copy is someone's source.
			if ( ! wasInstalled ) {
				succeeds( 'plugin', 'delete', 'axle-read-only-mode' );
			}
		} );

		test( 'agent calls a freeze refuses are in the audit log as refused', async ( { page } ) => {
			test.skip( ! installed, 'Axle Read-Only Mode could not be downloaded.' );
			const bot = await agent( 'frozen-bot' );
			const id = newPost( 'Frozen post' );

			wp( 'axle-read-only-mode', 'on', '--minutes=0' );
			try {
				const write = await bot.call( 'POST', `/wp/v2/posts/${ id }`, { title: 'Changed while frozen' } );
				expect( write.status ).toBe( 423 );
				const ability = await bot.ability( 'agent-governance-fixture/trash-post', { id } );
				expect( ability.status ).toBe( 423 );
			} finally {
				wp( 'axle-read-only-mode', 'off' );
			}

			expect( post( id, 'post_title' ) ).toBe( 'Frozen post' );
			expect( post( id, 'post_status' ) ).toBe( 'publish' );
			const rows = sql( `SELECT source, target, decision, result FROM wp_agent_governance_log WHERE identity = '${ bot.identity }' ORDER BY id` );
			expect( rows ).toEqual( [
				[ 'rest', `/wp/v2/posts/${ id }`, 'refused', 'axle_read_only_mode' ],
				[ 'ability', 'agent-governance-fixture/trash-post', 'refused', 'axle_read_only_mode' ],
			] );
			expect( Number( one( `SELECT COUNT(*) FROM wp_agent_governance_requests WHERE identity = '${ bot.identity }'` ) ) ).toBe( 0 );
			expect( JSON.parse( wp( 'agent-governance', 'log', `--identity=${ bot.uuid }`, '--status=refused', '--format=json' ) ) ).toHaveLength( 2 );

			await page.goto( `${ SCREEN }&tab=activity&agent_governance_outcome=refused&agent_governance_agent=${ encodeURIComponent( bot.identity ) }` );
			const shown = page.locator( '.agent-governance-activity tbody tr' );
			await expect( shown ).toHaveCount( 2 );
			await expect( shown.first() ).toContainText( 'Refused' );
			await expect( shown.first() ).toContainText( 'Axle Read-Only Mode freeze' );
			await bot.context.dispose();
		} );
	} );
} );
