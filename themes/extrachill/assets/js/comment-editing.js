/* global extrachillCommentEditing */
(function () {
	'use strict';

	const config = extrachillCommentEditing;

	function initialize(controls) {
		const article = controls.closest('article');
		const body = article.querySelector('[data-comment-body]');
		const actions = controls.querySelector('[data-comment-actions]');
		const editor = controls.querySelector('[data-comment-editor]');
		const blockContainer = controls.querySelector('[data-comment-block-editor]');
		const textarea = editor.querySelector('textarea');
		const notice = controls.querySelector('[data-comment-notice]');
		const edit = controls.querySelector('[data-comment-edit]');
		const remove = controls.querySelector('[data-comment-delete]');
		const confirmation = controls.querySelector('[data-comment-delete-confirmation]');
		const confirmDelete = controls.querySelector('[data-comment-delete-confirm]');
		const cancelDelete = controls.querySelector('[data-comment-delete-cancel]');
		const save = controls.querySelector('[data-comment-save]');
		const cancel = controls.querySelector('[data-comment-cancel]');
		const path = '/wp/v2/comments/' + controls.dataset.commentEditing;
		let raw = textarea.value;
		let mount = null;

		function showNotice(message, failed) {
			notice.className = failed ? 'notice notice-error' : 'notice notice-success';
			notice.textContent = message;
			notice.hidden = false;
		}

		function closeEditor() {
			mount?.unmount();
			mount = null;
			blockContainer.hidden = true;
			textarea.hidden = false;
			editor.hidden = true;
			actions.hidden = false;
			body.hidden = false;
			edit.focus();
		}

		async function change(method, data, onSuccess, trigger) {
			notice.hidden = true;
			controls.setAttribute('aria-busy', 'true');
			const buttons = [edit, remove, save, cancel, confirmDelete, cancelDelete];
			buttons.forEach((button) => { button.disabled = true; });
			let response;
			let failure;
			try {
				response = await wp.apiFetch({ path, method, data, headers: { 'X-WP-Nonce': config.nonce } });
			} catch (error) {
				failure = error?.message || config.error;
			} finally {
				buttons.forEach((button) => { button.disabled = false; });
				controls.removeAttribute('aria-busy');
			}

			if (failure) {
				showNotice(failure, true);
				trigger.focus();
				return;
			}

			onSuccess(response);
		}

		edit.addEventListener('click', () => {
			notice.hidden = true;
			textarea.value = raw;
			actions.hidden = true;
			body.hidden = true;
			editor.hidden = false;
			textarea.focus();

			// Use only the public dynamic mount API, with the new-comment settings.
			const blocks = window.blocksEverywhere;
			const settings = blocks?.getSettings?.('#comment');
			if (settings && typeof blocks.mountEditor === 'function') {
				blockContainer.hidden = false;
				try {
					mount = blocks.mountEditor(textarea, { settings, container: blockContainer });
				} catch {
					mount = null;
				}
				blockContainer.hidden = !mount;
				textarea.hidden = !!mount;
				if (mount) {
					// The block canvas mounts asynchronously; keep focus within the controls.
					save.focus();
				}
			}
		});

		blockContainer.addEventListener('blocksEverywhere:editor:error', () => {
			// The editor may report an error while React is still rendering it.
			queueMicrotask(() => {
				if (!mount) {
					return;
				}
				mount.unmount();
				mount = null;
				blockContainer.hidden = true;
				textarea.hidden = false;
				textarea.focus();
			});
		});

		cancel.addEventListener('click', closeEditor);
		save.addEventListener('click', () => {
			change('POST', { content: textarea.value }, (response) => {
				raw = response.content.raw;
				// Core supplies the same comment_text-filtered HTML as the template.
				body.innerHTML = response.content.rendered;
				closeEditor();
				showNotice(config.saved, false);
			}, save);
		});

		remove.addEventListener('click', () => {
			notice.hidden = true;
			actions.hidden = true;
			confirmation.hidden = false;
			cancelDelete.focus();
		});

		cancelDelete.addEventListener('click', () => {
			notice.hidden = true;
			confirmation.hidden = true;
			actions.hidden = false;
			remove.focus();
		});

		confirmDelete.addEventListener('click', () => {
			change('DELETE', undefined, () => {
				// Replace just this article, not its list item, which may contain replies.
				article.replaceChildren(notice);
				showNotice(config.deleted, false);
				notice.focus();
			}, confirmDelete);
		});

		controls.hidden = false;
	}

	document.querySelectorAll('[data-comment-editing]').forEach(initialize);
})();
