/**
 * recordGuestPrompt — report that the logged-out email step opened, or how far
 * the visitor got in it.
 *
 * Fire-and-forget POST to the extrachill-api guest attendance prompt adapter,
 * which records the anonymous `attendance_guest_prompted` funnel event
 * server-side, or `attendance_guest_step` when a step is given. Failures are
 * ignored: analytics never blocks the step.
 *
 * @package
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * @param {string} endpoint                 Prompt REST URL.
 * @param {Object} options                  Options.
 * @param {number} options.blogId           Events blog ID.
 * @param {string} options.analyticsContext Optional path attribution.
 * @param {string} options.step             Optional step reached: viewed|started|failed.
 * @return {Promise<void>} Settles when the request finishes.
 */
const recordGuestPrompt = (
	endpoint,
	{ blogId, analyticsContext, step } = {}
) => {
	if ( ! endpoint ) {
		return Promise.resolve();
	}

	const data = {};
	if ( blogId ) {
		data.blog_id = blogId;
	}
	if ( analyticsContext ) {
		data.analytics_context = analyticsContext;
	}
	if ( step ) {
		data.step = step;
	}

	try {
		return apiFetch( { url: endpoint, method: 'POST', data } )
			.then( () => undefined )
			.catch( () => undefined );
	} catch {
		return Promise.resolve();
	}
};

export default recordGuestPrompt;
