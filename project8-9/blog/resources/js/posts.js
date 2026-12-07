import { fetchPosts, fetchPost, deletePost, readResponse, getAuthToken, getCurrentUser } from './api.js';
import { renderListError, renderGuestState, escapeHtml, showToast } from './ui.js';
import { renderPagination } from './pagination.js';

let currentPostPage = 1;
const currentPostsMap = new Map();
let postRequest;
let postsRequest;

function canManagePost(post) {
    if (typeof post?.can_edit === 'boolean') return post.can_edit;
    const currentUser = getCurrentUser();
    if (!currentUser?.id) return false;
    const authorId = post?.user?.id ?? post?.user_id;
    return authorId !== undefined && authorId !== null && Number(authorId) === Number(currentUser.id);
}

export function clearPostTagFilter() {
    const url = new URL(window.location.href);
    url.searchParams.delete('tag');
    window.history.replaceState(null, '', url);
    document.getElementById('postTagFilter')?.classList.add('hidden');
}

export function clearPostAuthorFilter() {
    const url = new URL(window.location.href);
    url.searchParams.delete('author_id');
    window.history.replaceState(null, '', url);
    document.getElementById('postAuthorFilter')?.classList.add('hidden');
}

function formatAuthorPostsCount(count) {
    const mod10 = count % 10;
    const mod100 = count % 100;
    if (mod10 === 1 && mod100 !== 11) return `${count} стаття`;
    if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) return `${count} статті`;
    return `${count} статей`;
}

function renderAuthorLink(user, count) {
    const avatar = user?.avatar_url
        ? `<img src="${escapeHtml(user.avatar_url)}" alt="" loading="lazy" class="h-6 w-6 rounded-full object-cover">`
        : '<i class="fa-solid fa-user text-slate-500" aria-hidden="true"></i>';
    const name = escapeHtml(user?.username || 'Невідомий');
    const countBadge = typeof count === 'number'
        ? `<span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600" title="Опублікованих статей автора">${escapeHtml(formatAuthorPostsCount(count))}</span>`
        : '';

    if (user?.id) {
        return `<span class="inline-flex items-center gap-1.5"><a href="/?author_id=${user.id}" data-action="filter-author" data-author-id="${user.id}" title="Показати всі статті автора ${name}" class="inline-flex items-center gap-1 font-medium text-slate-700 hover:text-indigo-600 hover:underline transition-colors">${avatar}<span>${name}</span></a>${countBadge}</span>`;
    }

    return `<span class="inline-flex items-center gap-1.5 font-medium text-slate-600">${avatar}<span>${name}</span>${countBadge}</span>`;
}

function getPostExcerpt(description) {
    const characters = Array.from(description.replace(/\s+/g, ' ').trim());
    return characters.length > 240 ? `${characters.slice(0, 240).join('').trimEnd()}…` : characters.join('');
}

export async function loadPost(id) {
    postRequest?.abort();
    const request = new AbortController();
    postRequest = request;
    const header = document.getElementById('viewPostHeader');
    const description = document.getElementById('viewPostDescription');
    const meta = document.getElementById('viewPostMeta');
    const tags = document.getElementById('viewPostTags');
    const images = document.getElementById('viewPostImages');
    if (!getAuthToken()) {
        postRequest?.abort();
        header.textContent = '';
        meta.textContent = '';
        tags.textContent = '';
        if (images) images.replaceChildren();
        renderGuestState(description);
        return;
    }
    header.textContent = 'Завантаження статті…';
    description.textContent = '';
    meta.textContent = '';
    tags.textContent = '';
    if (images) images.replaceChildren();
    try {
        const json = await readResponse(await fetchPost(id, request.signal));
        if (request.signal.aborted) return;
        const post = json.data;
        header.textContent = post.header;
        description.textContent = post.description;
        meta.innerHTML = `
            ${renderAuthorLink(post.user, post.author_posts_count)}
            <span><i class="fa-regular fa-clock mr-1" aria-hidden="true"></i>${new Date(post.created_at).toLocaleString('uk-UA')}</span>
        `;
        tags.innerHTML = (post.tags || []).map(tag => `<a href="/?tag=${tag.id}" data-action="filter-tag" class="hover:underline">#${escapeHtml(tag.tag_name)}</a>`).join(' ');
        if (images) images.innerHTML = (post.images || []).map(image => `<a href="${escapeHtml(image.url)}" target="_blank" rel="noopener noreferrer" aria-label="Відкрити зображення статті"><img src="${escapeHtml(image.url)}" alt="Зображення статті" loading="lazy" class="aspect-square w-full rounded-xl object-cover hover:opacity-90"></a>`).join('');
    } catch (error) {
        if (request.signal.aborted) return;
        if (error.status === 401 && !getAuthToken()) {
            header.textContent = '';
            meta.textContent = '';
            tags.textContent = '';
            renderGuestState(description);
            return;
        }
        header.textContent = 'Не вдалося завантажити статтю';
        if (error.status === 404) error.message = 'Статтю не знайдено. Можливо, її видалено.';
        renderListError(description, error);
    }
}

export async function loadPosts(page = currentPostPage) {
    currentPostPage = page;
    const container = document.getElementById('postsList');
    const pagination = document.getElementById('postsPagination');
    if (!container) return;

    postsRequest?.abort();
    if (!getAuthToken()) {
        currentPostsMap.clear();
        if (pagination) pagination.replaceChildren();
        renderGuestState(container);
        return;
    }
    const request = new AbortController();
    postsRequest = request;
    const query = document.getElementById('postSearch')?.value.trim() || '';
    const searchParams = new URLSearchParams(window.location.search);
    const tagId = searchParams.get('tag');
    const authorId = searchParams.get('author_id');
    const tagFilter = document.getElementById('postTagFilter');
    const tagLabel = document.getElementById('postTagLabel');
    const authorFilter = document.getElementById('postAuthorFilter');
    const authorLabel = document.getElementById('postAuthorLabel');
    tagFilter?.classList.toggle('hidden', !tagId);
    if (tagLabel) {
        tagLabel.textContent = tagId ? 'Тег' : '';
        tagLabel.removeAttribute('title');
    }
    authorFilter?.classList.toggle('hidden', !authorId);
    if (authorLabel) {
        authorLabel.textContent = authorId ? 'Автор' : '';
        authorLabel.removeAttribute('title');
    }

    currentPostsMap.clear();
    if (pagination) pagination.innerHTML = '';
    container.innerHTML = '<div class="p-8 text-center text-slate-400">Завантаження статей...</div>';

    try {
        const res = await fetchPosts(page, query, request.signal, tagId, authorId);
        const json = await readResponse(res);
        if (request.signal.aborted) return;
        if (tagLabel && json.filter_tag) {
            tagLabel.textContent = `#${json.filter_tag.tag_name}`;
            tagLabel.title = tagLabel.textContent;
        }
        if (authorLabel && json.filter_author) {
            authorLabel.textContent = json.filter_author.username;
            authorLabel.title = `Автор: ${json.filter_author.username}`;
        }
        const posts = json.data || [];
        currentPostsMap.clear();
        posts.forEach(p => currentPostsMap.set(p.id, p));

        if (posts.length === 0) {
            const emptyMessage = query
                ? 'За цим заголовком статей не знайдено.'
                : authorId
                    ? 'У цього автора статей поки немає.'
                    : tagId
                        ? 'За цим тегом статей поки немає.'
                        : 'Статей поки немає. Створіть першу!';
            container.innerHTML = `<div class="p-8 text-center text-slate-400 bg-white border border-slate-200 rounded-2xl">${emptyMessage}</div>`;
            if (pagination) pagination.innerHTML = '';
            return;
        }

        container.innerHTML = posts.map(post => `
            <article class="bg-white border border-slate-200 rounded-2xl p-6 shadow-2xs hover:shadow-md transition">
                <div class="flex items-start justify-between gap-4">
                    <div class="flex-1 min-w-0">
                        <h3 class="text-lg font-bold text-slate-900 mb-2 break-words"><a href="/posts/${post.id}" class="hover:text-indigo-600">${escapeHtml(post.header)}</a></h3>
                        <p class="text-sm text-slate-600 leading-relaxed mb-3 line-clamp-3 break-words">${escapeHtml(getPostExcerpt(post.description))}</p>
                        <a href="/posts/${post.id}" class="inline-block text-sm font-semibold text-indigo-600 hover:text-indigo-700 hover:underline mb-4">Читати повністю</a>
                        
                        <div class="flex flex-wrap items-center gap-2 mb-4">
                            ${(post.tags || []).map(t => `
                                <a href="/?tag=${t.id}" data-action="filter-tag" class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-indigo-50 text-indigo-700 border border-indigo-100 hover:bg-indigo-100">
                                    #${escapeHtml(t.tag_name)}
                                </a>
                            `).join('')}
                        </div>

                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-400">
                            ${renderAuthorLink(post.user, post.author_posts_count)}
                            <span><i class="fa-regular fa-clock mr-1 text-slate-400"></i>${new Date(post.created_at).toLocaleString('uk-UA')}</span>
                        </div>
                    </div>

                    ${canManagePost(post) ? `
                    <div class="flex items-center space-x-2 shrink-0">
                        <button type="button" data-action="edit-post" data-id="${post.id}" aria-label="Редагувати статтю" class="action-icon-btn action-icon-btn-edit inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg p-2 text-slate-400 hover:bg-indigo-50 hover:text-indigo-600 active:scale-95 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 transition cursor-pointer" title="Редагувати">
                            <i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>
                        </button>
                        <button type="button" data-action="delete-post" data-id="${post.id}" aria-label="Видалити статтю" class="action-icon-btn action-icon-btn-delete inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg p-2 text-slate-400 hover:bg-rose-50 hover:text-rose-600 active:scale-95 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-rose-600 transition cursor-pointer" title="Видалити">
                            <i class="fa-solid fa-trash-can" aria-hidden="true"></i>
                        </button>
                    </div>` : ''}
                </div>
            </article>
        `).join('');

        renderPagination(pagination, json.meta || {}, 'page-posts', posts.length);
    } catch (err) {
        if (request.signal.aborted) return;
        if (err.status === 401 && !getAuthToken()) { renderGuestState(container); return; }
        renderListError(container, err);
    }
}

export function initPosts(onEdit, onTagSelected) {
    document.getElementById('postSearch')?.addEventListener('input', () => loadPosts(1));
    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-action]');
        if (!button || button.disabled) return;
        if (button.dataset.action === 'filter-tag') {
            if (document.getElementById('postDetail') || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            const targetUrl = new URL(button.href, window.location.origin);
            const currentUrl = new URL(window.location.href);
            const nextTag = targetUrl.searchParams.get('tag');
            if (nextTag) {
                currentUrl.searchParams.set('tag', nextTag);
            } else {
                currentUrl.searchParams.delete('tag');
            }
            window.history.replaceState(null, '', currentUrl);
            const searchInput = document.getElementById('postSearch');
            if (searchInput) searchInput.value = '';
            onTagSelected();
            return;
        }
        if (button.dataset.action === 'filter-author') {
            if (document.getElementById('postDetail') || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            const targetUrl = new URL(button.href, window.location.origin);
            const currentUrl = new URL(window.location.href);
            const nextAuthor = targetUrl.searchParams.get('author_id');
            if (nextAuthor) {
                currentUrl.searchParams.set('author_id', nextAuthor);
            } else {
                currentUrl.searchParams.delete('author_id');
            }
            window.history.replaceState(null, '', currentUrl);
            onTagSelected();
            return;
        }
        if (button.dataset.action === 'clear-author-filter') {
            if (document.getElementById('postDetail') || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            clearPostAuthorFilter();
            onTagSelected();
            return;
        }
        const id = Number(button.dataset.id);
        const post = currentPostsMap.get(id);
        if (button.dataset.action === 'edit-post' && post && canManagePost(post)) {
            onEdit(post);
        }
        if (button.dataset.action === 'page-posts') loadPosts(Number(button.dataset.page));
        if (button.dataset.action !== 'delete-post' || !post || !canManagePost(post) || !confirm('Ви впевнені, що хочете видалити цю статтю?')) return;
        try {
            await readResponse(await deletePost(id));
            showToast('Статтю видалено!');
            loadPosts();
        } catch (error) {
            showToast(error.message, true);
        }
    });
}
