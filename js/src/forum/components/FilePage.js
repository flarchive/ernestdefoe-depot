import extractText from 'flarum/common/utils/extractText';
import app from 'flarum/forum/app';
import Page from 'flarum/common/components/Page';
import PageStructure from 'flarum/forum/components/PageStructure';
import Button from 'flarum/common/components/Button';
import SplitDropdown from 'flarum/common/components/SplitDropdown';
import Dropdown from 'flarum/common/components/Dropdown';
import Icon from 'flarum/common/components/Icon';
import Tooltip from 'flarum/common/components/Tooltip';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import humanTime from 'flarum/common/helpers/humanTime';
import { api, state, bytes, number, compact } from '../depot-api';
import { t, Sparkline, Stars, Avatar, UserChip, CategoryLabels, SourceBadge, Cover, coverStyle, price, PriceBadge, fileTitle } from './bits';
import DownloadModal, { startDownload } from './DownloadModal';
import LightboxModal from './LightboxModal';
import ReviewModal from './ReviewModal';
import VersionModal from './VersionModal';
import EditFileModal from './EditFileModal';
import LinkDiscussionModal from './LinkDiscussionModal';

const shortDate = (d) => dayjs(d).format('ll');
const TABS = ['overview', 'versions', 'reviews', 'discussion'];
const KINDS = [
  ['added', 'fas fa-plus'],
  ['changed', 'fas fa-pen'],
  ['fixed', 'fas fa-wrench'],
];

/**
 * One file. Laid out like a discussion — hero across the top, content on the
 * left, a sidebar on the right — so it reads as part of the forum. The sidebar
 * holds everything needed to decide and download without scrolling.
 */
export default class FilePage extends Page {
  oninit(vnode) {
    super.oninit(vnode);
    this.tab = 'overview';
    this.starFilter = 0;
    this.open = { 0: true };
    this.file = null;
    this.missing = false;
    this.replying = null;
    this.load();
  }

  load() {
    return api.get('file', { slug: m.route.param('slug') }).then(
      (file) => {
        state.categories = file.categories;
        // Shared so Waymark's trail can name the file and its categories.
        state.file = file;
        this.file = file;
        m.redraw();
      },
      () => {
        this.missing = true;
        m.redraw();
      }
    );
  }

  view() {
    const file = this.file;
    if (!file) {
      return <PageStructure className="DepotFilePage">{this.missing ? this.notFound() : <LoadingIndicator display="block" />}</PageStructure>;
    }
    app.setTitle(fileTitle(file));
    app.setTitleCount(0);

    return (
      <PageStructure className="DepotFilePage" hero={() => this.hero(file)}>
        {!file.approved ? (
          <div className="DepotNotice">
            <Icon name="fas fa-hourglass-half" />
            <span>{t('file.pending')}</span>
            {file.canModerate ? (
              <Button className="Button Button--small Button--primary" onclick={() => this.act(`files/${file.id}/approve`)}>
                {t('file.approve')}
              </Button>
            ) : null}
          </div>
        ) : null}
        <div className="DepotFile">
          <div className="DepotFile-main">
            <nav className="DepotTabs" role="tablist">
              {TABS.map((tab) => (
                <button
                  type="button"
                  role="tab"
                  aria-selected={this.tab === tab ? 'true' : 'false'}
                  className={this.tab === tab ? 'is-active' : ''}
                  onclick={() => (this.tab = tab)}
                >
                  {t(`file.tab_${tab}`)}
                  {this.tabCount(file, tab)}
                </button>
              ))}
            </nav>
            <div className="DepotFile-panel" role="tabpanel">
              {this[this.tab](file)}
            </div>
          </div>
          <aside className="DepotFile-side">{this.side(file)}</aside>
        </div>
      </PageStructure>
    );
  }

  /** The uploader may sell their own upload through Kiosk Sellers (Kiosk decides who may sell). */
  sellsOwn(file) {
    const me = app.session.user;
    return !!(
      me &&
      app.forum.attribute('kioskCanSell') &&
      'ernestdefoe-kiosk' in flarum.extensions &&
      file.user &&
      String(file.user.id) === me.id() &&
      file.source === 'upload' &&
      file.approved
    );
  }

  act(path, body) {
    return api.post(path, body).then(() => this.load());
  }

  tabCount(file, tab) {
    const n = { versions: file.versions.length, reviews: file.ratings, discussion: file.discussion && file.discussion.replies }[tab];
    return n ? <span className="DepotTabs-count">{compact(n)}</span> : null;
  }

  notFound() {
    return (
      <div className="container DepotEmpty">
        <Icon name="fas fa-box-open" />
        <h3>{t('file.missing_title')}</h3>
        <a className="Button" href={app.route('depot.index')}>
          {t('file.missing_back')}
        </a>
      </div>
    );
  }

  hero(file) {
    const v = file.version || {};
    return (
      <header className="DepotFileHero">
        {/* Clipped here, not on the header, so File controls can open past its edge. */}
        <div className="DepotFileHero-art">
          <div className={`DepotFileHero-backdrop ${file.cover ? '' : 'Depot-cover--empty'}`} style={coverStyle(file, 'thumb')} />
        </div>
        <div className="Page-container container DepotFileHero-inner">
          {Cover({ file, className: 'DepotFileHero-cover' })}
          <div className="DepotFileHero-text">
            <div className="DepotFileHero-labels">
              {CategoryLabels({ slug: file.category })}
              {SourceBadge({ file })}
              {PriceBadge({ file })}
              {file.featured ? (
                <span className="Depot-badge">
                  <Icon name="fas fa-star" /> {t('file.featured')}
                </span>
              ) : null}
            </div>
            <h1 className="DepotFileHero-title">{file.title}</h1>
            {file.tagline ? <p className="DepotFileHero-tagline">{file.tagline}</p> : null}
            <div className="DepotFileHero-meta">
              {UserChip({ user: file.user })}
              {v.version ? (
                <span>
                  v{v.version} · {t('file.updated', { time: humanTime(v.date) })}
                </span>
              ) : null}
              {file.ratings ? (
                <span className="DepotFileHero-rating">
                  {Stars({ value: file.rating })} {file.rating.toFixed(1)} <span className="Depot-dim">({number(file.ratings)})</span>
                </span>
              ) : null}
            </div>
          </div>
          {file.canEdit || file.canModerate || file.canLinkDiscussion ? <div className="DepotFileHero-controls">{this.controls(file)}</div> : null}
        </div>
      </header>
    );
  }

  controls(file) {
    const edit = (onsave) => app.modal.show(EditFileModal, { file, onsave });
    return (
      <Dropdown buttonClassName="Button" label={t('file.controls')} accessibleToggleLabel={t('file.controls')} menuClassName="Dropdown-menu--right">
        {file.canEdit ? (
          <Button icon="fas fa-plus" onclick={() => app.modal.show(VersionModal, { file, onsave: () => this.load() })}>
            {t('file.new_version')}
          </Button>
        ) : null}
        {file.canEdit ? (
          <Button
            icon="fas fa-pen"
            onclick={() => edit((slug) => (slug !== file.slug ? m.route.set(app.route('depot.file', { slug })) : this.load()))}
          >
            {t('file.edit')}
          </Button>
        ) : null}
        {file.canLinkDiscussion ? (
          <Button icon="far fa-comments" onclick={() => app.modal.show(LinkDiscussionModal, { file, onsave: () => this.load() })}>
            {file.discussion ? t('file.change_discussion') : t('file.link_discussion')}
          </Button>
        ) : null}
        {file.canModerate ? (
          <Button icon={file.featured ? 'far fa-star' : 'fas fa-star'} onclick={() => this.act(`files/${file.id}/feature`)}>
            {file.featured ? t('file.unfeature') : t('file.feature')}
          </Button>
        ) : null}
        {this.sellsOwn(file) ? (
          <Button
            icon="fas fa-cash-register"
            onclick={() => m.route.set(app.route('kiosk.selling', file.paid ? {} : { sell: 'depot-file:' + file.id }))}
          >
            {file.paid ? t('file.manage_listing') : t('file.sell_own')}
          </Button>
        ) : null}
        {file.canSell ? (
          <Button icon={file.paid ? 'fas fa-lock-open' : 'fas fa-store'} onclick={() => this.act(`files/${file.id}/sell`, { paid: !file.paid })}>
            {file.paid ? t('file.make_free') : t('file.sell')}
          </Button>
        ) : null}
        {file.canEdit ? (
          <Button icon="far fa-trash-alt" onclick={() => this.remove(file)}>
            {t('file.delete')}
          </Button>
        ) : null}
      </Dropdown>
    );
  }

  remove(file) {
    // The same confirm Flarum itself uses before deleting a discussion.
    if (!confirm(extractText(t('file.delete_confirm', { title: file.title })))) return;
    api.del(`files/${file.id}`).then(() => m.route.set(app.route('depot.index')));
  }

  // ---------------------------------------------------------------- overview

  overview(file) {
    const v = file.versions[0];
    const shots = file.screenshots;
    return (
      <div className="DepotOverview">
        {shots.length ? (
          <div className={`DepotGallery DepotGallery--${Math.min(shots.length, 5)}`}>
            {shots.slice(0, 5).map((shot, i) => (
              <button
                type="button"
                className="DepotGallery-item"
                style={{ backgroundImage: `url(${i === 0 ? shot.full : shot.thumb})` }}
                aria-label={t('file.screenshot', { n: i + 1 })}
                onclick={() => app.modal.show(LightboxModal, { shots, index: i, title: file.title })}
              >
                {i === 4 && shots.length > 5 ? <span>+{shots.length - 5}</span> : null}
              </button>
            ))}
          </div>
        ) : null}

        {file.description ? (
          <div className="DepotProse">
            {file.description.split(/(?:\r?\n){2,}/).map((p) => (
              <p>{p}</p>
            ))}
          </div>
        ) : null}

        {file.compat.length || file.game || file.fields.length || file.licence ? (
          <section className="DepotFacts">
            <h3>{t('file.at_a_glance')}</h3>
            <dl>
              {file.compat.length || file.game
                ? [
                    <dt>{t('file.works_with')}</dt>,
                    <dd>
                      {file.game ? <span className="Depot-dim">{file.game}</span> : null}
                      <span className="DepotFacts-chips">
                        {file.compat.map((c, i) => (
                          <span className={`Depot-chip Depot-chip--static ${i === 0 ? 'is-active' : ''}`}>{c}</span>
                        ))}
                      </span>
                    </dd>,
                  ]
                : null}
              {file.fields.map(([k, val]) => [<dt>{k}</dt>, <dd>{val}</dd>])}
              {file.licence ? [<dt>{t('file.licence')}</dt>, <dd>{file.licence}</dd>] : null}
            </dl>
          </section>
        ) : null}

        {file.requires.length ? (
          <section className="DepotRequires">
            <h3>{t('file.requires')}</h3>
            {file.requires.map((r) => (
              <div className="DepotRequires-item">
                <Icon name={r.optional ? 'fas fa-puzzle-piece' : 'fas fa-link'} />
                <div>
                  <b>{r.name}</b>
                  {r.note ? <span className="Depot-dim">{r.note}</span> : null}
                </div>
                <span className={`Depot-pill ${r.optional ? '' : 'Depot-pill--warn'}`}>{r.optional ? t('file.optional') : t('file.required')}</span>
              </div>
            ))}
          </section>
        ) : null}

        {file.install.length ? (
          <section className="DepotInstall">
            <h3>{t('file.install')}</h3>
            <ol className="Depot-steps">
              {file.install.map((s) => (
                <li>{s}</li>
              ))}
            </ol>
          </section>
        ) : null}

        {v && this.hasChanges(v) ? (
          <section className="DepotLatest">
            <div className="DepotLatest-head">
              <h3>{t('file.whats_new', { version: v.version })}</h3>
              <button type="button" className="Button Button--link" onclick={() => (this.tab = 'versions')}>
                {t('file.all_versions')} <Icon name="fas fa-arrow-right" />
              </button>
            </div>
            {this.changes(v)}
          </section>
        ) : null}

        {this.more(file)}
      </div>
    );
  }

  hasChanges(v) {
    return KINDS.some(([k]) => v.changelog[k].length);
  }

  more(file) {
    if (!file.related.length) return null;
    return (
      <section className="DepotMore">
        <h3>{t('file.more_like_this')}</h3>
        <div className="DepotMore-grid">
          {file.related.map((f) => (
            <a className="DepotMore-item" href={app.route('depot.file', { slug: f.slug })}>
              {Cover({ file: f, className: 'DepotMore-art' })}
              <span>
                <b>{f.title}</b>
                <span className="Depot-dim">
                  <Icon name="fas fa-download" /> {compact(f.downloads)}
                  {f.ratings ? [' · ', f.rating.toFixed(1), ' ', <Icon name="fas fa-star" />] : null}
                </span>
              </span>
            </a>
          ))}
        </div>
      </section>
    );
  }

  changes(v) {
    if (!this.hasChanges(v)) return <p className="Depot-dim">{t('file.no_changelog')}</p>;
    return (
      <div className="DepotChanges">
        {KINDS.filter(([k]) => v.changelog[k].length).map(([k, icon]) => (
          <div className={`DepotChanges-group DepotChanges-group--${k}`}>
            <span className="DepotChanges-kind">
              <Icon name={icon} /> {t(`file.change_${k}`)}
            </span>
            <ul>
              {v.changelog[k].map((c) => (
                <li>{c}</li>
              ))}
            </ul>
          </div>
        ))}
      </div>
    );
  }

  // ---------------------------------------------------------------- versions

  versions(file) {
    return (
      <ol className="DepotTimeline">
        {file.versions.map((v, i) => (
          <li className={`DepotTimeline-item ${i === 0 ? 'is-latest' : ''} ${this.open[i] ? 'is-open' : ''}`}>
            <span className="DepotTimeline-dot" />
            <div className="DepotTimeline-card">
              <button
                type="button"
                className="DepotTimeline-head"
                aria-expanded={this.open[i] ? 'true' : 'false'}
                onclick={() => (this.open[i] = !this.open[i])}
              >
                <span className="DepotTimeline-version">v{v.version}</span>
                {i === 0 ? <span className="Depot-pill Depot-pill--fresh">{t('file.latest')}</span> : null}
                <span className="Depot-dim">
                  {[
                    shortDate(v.date),
                    file.source === 'github' ? 'GitHub' : v.external ? v.host || t('file.external') : bytes(v.size),
                    file.package ? null : t('file.version_downloads', { count: number(v.downloads) }),
                  ]
                    .filter(Boolean)
                    .reduce((out, part, i) => (i ? [...out, ' · ', part] : [part]), [])}
                </span>
                <Icon name={this.open[i] ? 'fas fa-chevron-up' : 'fas fa-chevron-down'} className="DepotTimeline-caret" />
              </button>
              {this.open[i] ? (
                <div className="DepotTimeline-body">
                  {this.changes(v)}
                  <div className="DepotTimeline-foot">
                    {v.sha256 ? (
                      <code className="DepotTimeline-sha" title="SHA-256">
                        <Icon name="fas fa-shield-alt" /> {v.sha256.slice(0, 16)}…
                      </code>
                    ) : (
                      <span />
                    )}
                    <span className="DepotTimeline-actions">
                      {file.canEdit && file.versions.length > 1 ? (
                        <Button
                          className="Button Button--icon Button--link"
                          icon="far fa-trash-alt"
                          aria-label={t('file.delete_version')}
                          onclick={() => this.removeVersion(v)}
                        />
                      ) : null}
                      {file.source === 'github' ? (
                        v.releaseUrl ? (
                          <a className={`Button ${i === 0 ? 'Button--primary' : ''}`} href={v.releaseUrl} target="_blank" rel="noopener noreferrer">
                            <Icon name="fab fa-github" /> {t('file.release_notes')}
                          </a>
                        ) : null
                      ) : file.canDownload ? (
                        <Button
                          className={`Button ${i === 0 ? 'Button--primary' : ''}`}
                          icon="fas fa-download"
                          onclick={() => this.download(file, v)}
                        >
                          {t('file.download_version', { version: v.version })}
                        </Button>
                      ) : null}
                    </span>
                  </div>
                </div>
              ) : null}
            </div>
          </li>
        ))}
      </ol>
    );
  }

  removeVersion(v) {
    if (!confirm(extractText(t('file.delete_version_confirm', { version: v.version })))) return;
    api.del(`versions/${v.id}`).then(() => this.load());
  }

  download(file, v) {
    startDownload(v);
    app.modal.show(DownloadModal, { file, version: v, onwatch: (r) => Object.assign(file, r) });
  }

  // ---------------------------------------------------------------- reviews

  reviews(file) {
    const total = file.distribution.reduce((a, b) => a + b, 0) || 1;
    const shown = file.reviews.filter((r) => !this.starFilter || r.rating === this.starFilter);
    const write = () => app.modal.show(ReviewModal, { file, review: file.myReview, onsave: () => this.load() });

    return (
      <div className="DepotReviews">
        <div className="DepotReviews-summary">
          <div className="DepotReviews-score">
            <b>{file.ratings ? file.rating.toFixed(1) : '–'}</b>
            {Stars({ value: file.rating, size: 'Depot-stars--large' })}
            <span className="Depot-dim">{t('file.ratings', { count: number(file.ratings) })}</span>
          </div>
          <div className="DepotReviews-bars">
            {file.distribution.map((n, i) => {
              const star = 5 - i;
              return (
                <button
                  type="button"
                  className={`DepotReviews-bar ${this.starFilter === star ? 'is-active' : ''}`}
                  onclick={() => (this.starFilter = this.starFilter === star ? 0 : star)}
                  aria-pressed={this.starFilter === star ? 'true' : 'false'}
                >
                  <span>
                    {star} <Icon name="fas fa-star" />
                  </span>
                  <span className="DepotReviews-track">
                    <i style={{ width: `${(n / total) * 100}%` }} />
                  </span>
                  <span className="Depot-dim">{n}</span>
                </button>
              );
            })}
          </div>
          {file.canReview ? (
            <Button className="Button Button--primary" icon={file.myReview ? 'fas fa-pen' : 'far fa-star'} onclick={write}>
              {file.myReview ? t('file.edit_review') : t('file.write_review')}
            </Button>
          ) : !app.session.user ? (
            <Button className="Button" onclick={() => app.modal.show(() => import('flarum/forum/components/LogInModal'))}>
              {t('file.login_to_review')}
            </Button>
          ) : (
            <span />
          )}
        </div>

        {shown.length ? (
          shown.map((r) => this.reviewItem(file, r))
        ) : (
          <p className="Depot-dim DepotReviews-none">{file.reviews.length ? t('file.no_reviews_filtered') : t('file.no_reviews')}</p>
        )}
      </div>
    );
  }

  reviewItem(file, r) {
    const mine = app.session.user && r.user && String(r.user.id) === app.session.user.id();
    return (
      <article className="DepotReview">
        {Avatar({ user: r.user })}
        <div className="DepotReview-body">
          <header>
            <b>{r.user ? r.user.displayName : '?'}</b>
            {Stars({ value: r.rating })}
            <span className="Depot-dim">
              {humanTime(r.date)}
              {r.version ? [' · ', t('file.reviewed_version', { version: r.version })] : null}
            </span>
          </header>
          {r.body ? <p>{r.body}</p> : null}
          {this.replying === r.id ? (
            this.replyEditor(r)
          ) : r.reply ? (
            <div className="DepotReview-reply">
              {Avatar({ user: file.user, className: 'Avatar--mini' })}
              <div>
                <b>{file.user ? file.user.displayName : ''}</b> <span className="Depot-pill">{t('file.author')}</span>
                <p>{r.reply}</p>
              </div>
            </div>
          ) : null}
          <div className="DepotReview-actions">
            {app.session.user && !mine ? (
              <button
                type="button"
                className={`DepotReview-helpful ${r.helpfulByMe ? 'is-active' : ''}`}
                aria-pressed={r.helpfulByMe ? 'true' : 'false'}
                onclick={() => this.helpful(r)}
              >
                <Icon name={r.helpfulByMe ? 'fas fa-thumbs-up' : 'far fa-thumbs-up'} /> {t('file.helpful', { count: r.helpful })}
              </button>
            ) : r.helpful ? (
              <span className="Depot-dim">{t('file.helpful', { count: r.helpful })}</span>
            ) : null}
            {file.canEdit && !mine && this.replying !== r.id ? (
              <button
                type="button"
                className="Button Button--link Button--small"
                onclick={() => ((this.replying = r.id), (this.replyText = r.reply || ''))}
              >
                {r.reply ? t('file.edit_reply') : t('file.reply')}
              </button>
            ) : null}
            {mine || file.canModerate ? (
              <button type="button" className="Button Button--link Button--small" onclick={() => this.removeReview(r)}>
                {t('file.delete_review')}
              </button>
            ) : null}
          </div>
        </div>
      </article>
    );
  }

  replyEditor(r) {
    const save = () =>
      api.post(`reviews/${r.id}/reply`, { reply: this.replyText }).then((res) => {
        r.reply = res.reply;
        this.replying = null;
        m.redraw();
      });
    return (
      <div className="DepotReview-replyEditor">
        <textarea
          className="FormControl"
          rows="3"
          aria-label={t('file.reply')}
          placeholder={t('file.reply_placeholder').toString()}
          value={this.replyText}
          oninput={(e) => (this.replyText = e.target.value)}
          oncreate={(vnode) => vnode.dom.focus()}
        />
        <div>
          <Button className="Button Button--primary Button--small" onclick={save}>
            {t('file.reply_save')}
          </Button>
          <Button className="Button Button--link Button--small" onclick={() => (this.replying = null)}>
            {t('file.cancel')}
          </Button>
        </div>
      </div>
    );
  }

  helpful(r) {
    api.post(`reviews/${r.id}/helpful`, { helpful: !r.helpfulByMe }).then((res) => {
      Object.assign(r, res);
      m.redraw();
    });
  }

  removeReview(r) {
    if (!confirm(t('file.delete_review_confirm').toString())) return;
    api.del(`reviews/${r.id}`).then(() => this.load());
  }

  // ---------------------------------------------------------------- discussion

  discussion(file) {
    const d = file.discussion;
    if (!d) return <p className="Depot-dim DepotReviews-none">{file.approved ? t('file.no_thread') : t('file.thread_after_approval')}</p>;
    if (!this.posts) this.loadPosts(d);

    return (
      <div className="DepotDiscussion">
        <div className="DepotThread">
          <Icon name="far fa-comments" />
          <div>
            <b>{d.title}</b>
            <span className="Depot-dim">
              {t('file.thread_meta', { count: d.replies })}
              {d.tag
                ? [
                    ' · ',
                    <span className="Depot-label" style={{ '--label-color': d.tag.color || 'var(--control-color)' }}>
                      {d.tag.name}
                    </span>,
                  ]
                : null}
            </span>
          </div>
          <a className="Button" href={d.url}>
            {t('file.thread_open')}
          </a>
        </div>
        {this.posts === 'loading' ? <LoadingIndicator /> : null}
        {Array.isArray(this.posts)
          ? this.posts.map((p) => {
              const user = p.user();
              return (
                <article className="DepotPost">
                  <header>
                    {user ? <img className="Avatar Avatar--mini" src={user.avatarUrl() || ''} hidden={!user.avatarUrl()} alt="" /> : null}
                    <b>{user ? user.displayName() : ''}</b>
                    <span className="Depot-dim">{humanTime(p.createdAt())}</span>
                  </header>
                  {/* Flarum's own rendered post, exactly as the discussion shows it. */}
                  <div className="Post-body">{m.trust(p.contentHtml())}</div>
                </article>
              );
            })
          : null}
        <a className="DepotReply" href={d.url}>
          <Icon name="fas fa-reply" />
          <span>{t('file.reply_in_thread')}</span>
        </a>
      </div>
    );
  }

  /** The latest few posts through Flarum's own API, so permissions, hidden posts and formatting are core's. */
  loadPosts(d) {
    this.posts = 'loading';
    app.store.find('posts', { filter: { discussion: String(d.id), type: 'comment' }, sort: '-createdAt', page: { limit: 4 } }).then(
      (posts) => {
        this.posts = [...posts].reverse();
        m.redraw();
      },
      () => (this.posts = [])
    );
  }

  // ---------------------------------------------------------------- sidebar

  side(file) {
    const v = file.versions[0];
    const total30 = file.trend.reduce((a, b) => a + b, 0);
    const u = file.user;
    const product = file.source === 'product';

    return [
      product ? this.productCard(file) : file.source === 'github' ? this.installCard(file) : v ? this.downloadCard(file, v) : null,

      <div className="DepotSideCard">
        {/* A product is licensed, not downloaded: no trend, and no count until there is one, since a zero reads as "nobody uses this". */}
        {!product || file.downloads > 0 ? (
          <div className="DepotSideCard-row">
            <div>
              <b className="DepotSideCard-big">{number(file.downloads)}</b>
              <span className="Depot-dim">
                {product ? t('file.total_sites') : file.package ? t('file.total_installs') : t('file.total_downloads')}
              </span>
            </div>
            {!product ? (
              <div className="DepotSideCard-trend">
                {Sparkline({ values: file.trend, width: 120, height: 36 })}
                <span className="Depot-dim">{t('file.last_30', { count: number(total30) })}</span>
              </div>
            ) : null}
          </div>
        ) : null}
        <dl className="DepotStats">
          {v && !file.package && !product ? [<dt>{t('file.this_version')}</dt>, <dd>{number(v.downloads)}</dd>] : null}
          <dt>{t('file.first_released')}</dt>
          <dd>{shortDate(file.firstReleased || file.created)}</dd>
          <dt>{t('file.versions')}</dt>
          <dd>{file.versions.length}</dd>
        </dl>
      </div>,

      file.docsUrl ? (
        <div className="DepotSideCard DepotSideCard--source DepotSideCard--docs">
          <Icon name="fas fa-book" />
          <div>
            <a href={file.docsUrl}>
              <b>{t('file.documentation')}</b>
            </a>
            <span className="Depot-dim">{t('file.documentation_help')}</span>
          </div>
        </div>
      ) : null,

      v && v.sha256 ? (
        <div className="DepotSideCard">
          <h4 className="DepotSideCard-label">SHA-256</h4>
          <div className="Depot-copy Depot-copy--small">
            <code>{v.sha256}</code>
            <Button
              className="Button Button--icon"
              icon={this.copied === true ? 'fas fa-check' : 'far fa-copy'}
              aria-label={t('download.copy')}
              onclick={() => this.copy(v.sha256)}
            />
          </div>
        </div>
      ) : null,

      file.source === 'github' ? (
        <div className="DepotSideCard DepotSideCard--source">
          <Icon name="fab fa-github" />
          <div>
            <a href={`https://github.com/${file.repo}`} target="_blank" rel="noopener noreferrer">
              <b>{file.repo}</b>
            </a>
            <span className="Depot-dim">{t('file.github_sync')}</span>
          </div>
        </div>
      ) : null,

      u ? (
        <div className="DepotSideCard DepotSideCard--author">
          {Avatar({ user: u, className: 'Avatar--large' })}
          <div>
            <b>{u.displayName}</b>
            {file.author ? (
              <span className="Depot-dim">{t('file.author_stats', { files: file.author.files, downloads: compact(file.author.downloads) })}</span>
            ) : null}
          </div>
          <a className="Button Button--small" href={app.route('user', { username: u.slug })}>
            {t('file.view_profile')}
          </a>
        </div>
      ) : null,

      <details className="DepotSideCard DepotApi">
        <summary>
          <Icon name="fas fa-code" /> {t('file.api')}
        </summary>
        <p className="Depot-dim">{t('file.api_help')}</p>
        <pre>{`GET ${file.updateUrl}`}</pre>
      </details>,
    ];
  }

  /**
   * A paid file for someone who hasn't bought it: Kiosk's own offer, so every
   * Buy button on the forum is the same.
   */
  offer(file) {
    let LockedNotice = null;
    try {
      const mod = flarum.reg.get('ernestdefoe-kiosk', 'forum/components/LockedNotice');
      LockedNotice = mod && (mod.default || mod);
    } catch (e) {
      LockedNotice = null;
    }

    return (
      <div className="DepotOffer">
        <p className="Depot-dim">
          <Icon name="fas fa-lock" /> {t('file.paid_notice')}
        </p>
        {!app.session.user ? (
          <Button className="Button Button--primary Button--large" onclick={() => app.modal.show(() => import('flarum/forum/components/LogInModal'))}>
            {t('file.login_to_buy')}
          </Button>
        ) : LockedNotice ? (
          m(LockedNotice, { type: 'depot-file', id: file.id, title: t('file.buy_title') })
        ) : null}
      </div>
    );
  }

  /** An uploaded or linked file: the download button, its older versions, and Watch. */
  downloadCard(file, v) {
    return (
      <div className="DepotSideCard DepotSideCard--download">
        {file.canDownload ? (
          <SplitDropdown
            className="DepotDownloadSplit"
            buttonClassName="Button Button--primary Button--large"
            icon="fas fa-download"
            accessibleToggleLabel={t('file.older_versions')}
          >
            <Button icon="fas fa-download" onclick={() => this.download(file, v)}>
              {t('file.download', { version: v.version })}
            </Button>
            {file.versions.slice(1, 8).map((old) => (
              <Button icon="fas fa-history" onclick={() => this.download(file, old)}>
                {t('file.download_old', { version: old.version, time: humanTime(old.date) })}
              </Button>
            ))}
          </SplitDropdown>
        ) : file.paid ? (
          this.offer(file)
        ) : (
          <Button className="Button Button--large" disabled>
            {app.session.user ? t('file.no_download_permission') : t('file.login_to_download')}
          </Button>
        )}
        <div className="DepotSideCard-sub">
          {[
            v.external ? v.host : v.filename && v.filename.includes('.') ? v.filename.split('.').pop().toUpperCase() : null,
            v.size ? bytes(v.size) : null,
            t('file.released', { time: humanTime(v.date) }),
          ]
            .filter(Boolean)
            .reduce((out, part, i) => (i ? [...out, ' · ', part] : [part]), [])}
        </div>
        {app.session.user ? (
          <Button
            className={`Button DepotWatch ${file.watching ? 'is-active' : ''}`}
            icon={file.watching ? 'fas fa-bell' : 'far fa-bell'}
            onclick={() => this.watch(file)}
          >
            {file.watching ? t('file.watching') : t('file.watch')}
          </Button>
        ) : null}
        <div className="DepotSideCard-trust">
          {v.sha256 ? (
            <Tooltip text={t('file.verified_tooltip')}>
              <span>
                <Icon name="fas fa-shield-alt" /> {t('file.verified')}
              </span>
            </Tooltip>
          ) : (
            <span />
          )}
          <span>
            <Icon name="far fa-eye" /> {t('file.watchers', { count: number(file.watchers) })}
          </span>
        </div>
      </div>
    );
  }

  /**
   * A store's product: its prices and a way to buy it, or — for someone who
   * already owns it — how to install it, in the store's own words.
   */
  productCard(file) {
    const access = file.access || {};
    return (
      <div className="DepotSideCard DepotSideCard--download DepotSideCard--product">
        {access.owned
          ? [
              <div className="DepotOwned">
                <Icon name="fas fa-check-circle" /> {t('file.owned')}
              </div>,
              ...(access.install || []).map((line, i) => (
                <div className="Depot-copy Depot-copy--small">
                  <code>{line}</code>
                  <Button
                    className="Button Button--icon"
                    icon={this.copied === `i${i}` ? 'fas fa-check' : 'far fa-copy'}
                    aria-label={t('download.copy')}
                    onclick={() => this.copy(line, `i${i}`)}
                  />
                </div>
              )),
              access.manageUrl ? (
                <a className="Button" href={access.manageUrl}>
                  {t('file.manage_licence')}
                </a>
              ) : null,
            ]
          : [
              <h4 className="DepotSideCard-label">{t('file.get_it')}</h4>,
              <ul className="DepotTiers">
                {(file.tiers || []).map((tier) => (
                  <li>
                    <span>{tier.name}</span>
                    <b>{price(tier)}</b>
                  </li>
                ))}
              </ul>,
              file.buyUrl ? (
                <a className="Button Button--primary Button--large DepotBuy" href={file.buyUrl}>
                  <Icon name="fas fa-tag" /> {t('file.buy')}
                </a>
              ) : null,
            ]}
        {app.session.user ? (
          <Button
            className={`Button DepotWatch ${file.watching ? 'is-active' : ''}`}
            icon={file.watching ? 'fas fa-bell' : 'far fa-bell'}
            onclick={() => this.watch(file)}
          >
            {file.watching ? t('file.watching') : t('file.watch')}
          </Button>
        ) : null}
      </div>
    );
  }

  /**
   * A GitHub-linked file is not downloaded from the forum. A Composer package
   * shows the install command (its count is Packagist's installs); anything
   * else links to its releases on GitHub.
   */
  installCard(file) {
    const command = file.package ? `composer require ${file.package}` : null;
    return (
      <div className="DepotSideCard DepotSideCard--download DepotSideCard--install">
        {command
          ? [
              <h4 className="DepotSideCard-label">{t('file.install_with_composer')}</h4>,
              <div className="Depot-copy">
                <code>{command}</code>
                <Button
                  className="Button Button--icon"
                  icon={this.copied === 'install' ? 'fas fa-check' : 'far fa-copy'}
                  aria-label={t('download.copy')}
                  onclick={() => this.copy(command, 'install')}
                />
              </div>,
            ]
          : null}
        <a
          className={`Button Button--large ${command ? '' : 'Button--primary'} DepotGitHubButton`}
          href={`https://github.com/${file.repo}`}
          target="_blank"
          rel="noopener noreferrer"
        >
          <Icon name="fab fa-github" /> {t('file.view_on_github')}
        </a>
        {app.session.user ? (
          <Button
            className={`Button DepotWatch ${file.watching ? 'is-active' : ''}`}
            icon={file.watching ? 'fas fa-bell' : 'far fa-bell'}
            onclick={() => this.watch(file)}
          >
            {file.watching ? t('file.watching') : t('file.watch')}
          </Button>
        ) : null}
        <div className="DepotSideCard-trust">
          {file.package ? (
            <span>
              <Icon name="fas fa-box" /> {t('file.counted_by_packagist')}
            </span>
          ) : (
            <span />
          )}
          <span>
            <Icon name="far fa-eye" /> {t('file.watchers', { count: number(file.watchers) })}
          </span>
        </div>
      </div>
    );
  }

  watch(file) {
    api.post(`files/${file.id}/watch`, { watch: !file.watching }).then((r) => {
      file.watching = r.watching;
      file.watchers = r.watchers;
      m.redraw();
    });
  }

  copy(text, id = true) {
    if (!navigator.clipboard) return;
    navigator.clipboard.writeText(text).then(
      () => {
        this.copied = id;
        m.redraw();
        setTimeout(() => ((this.copied = false), m.redraw()), 1800);
      },
      () => {}
    );
  }
}
