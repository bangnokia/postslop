import { useEffect, useRef, useState } from "react";
import { api, destinationName, GROUP_NAME, handleOf, PLATFORMS, PLATFORM_NAMES, siteOf, storedToken, withAccount, type Account, type AccountId, type Accounts, type Platform } from "../api";
import { Icon } from "../components/icons";
import { when } from "../compose";
import { PageHeader } from "../shell";
import { PlatformIcon, usable, type AccountState } from "../ui";

type State = "checking" | "ready" | "attention" | "off" | "missing";
type Browser = "chrome" | "firefox";

const STATE_LABELS: Record<State, string> = { checking: "Checking", ready: "Ready", attention: "Needs attention", off: "Off", missing: "Not connected" };

interface SiteGuide {
  url: string;
  urlLabel: string;
  handleLabel: string;
  handlePlaceholder: string;
  handleHint: string;
  summary: string;
  steps: string[];
  defaultBrowser: Browser;
}

const SITE_GUIDES: Record<Platform, SiteGuide> = {
  x: {
    url: "https://x.com/",
    urlLabel: "x.com",
    handleLabel: "X handle",
    handlePlaceholder: "yourname",
    handleHint: "Your @handle on x.com, without the @.",
    summary: "Text up to 280 chars, up to 4 images, or 1 video.",
    steps: ["Open x.com in your browser and confirm which account is signed in."],
    defaultBrowser: "chrome",
  },
  bluesky: {
    url: "https://bsky.app/",
    urlLabel: "bsky.app",
    handleLabel: "Bluesky handle",
    handlePlaceholder: "yourname.bsky.social",
    handleHint: "Your full Bluesky handle, including the domain (such as name.bsky.social).",
    summary: "Text up to 300 chars, up to 4 images, or 1 video.",
    steps: ["Open bsky.app in your browser and make sure your account is active."],
    defaultBrowser: "chrome",
  },
  "dev-null": {
    url: "https://dev-null.sh/",
    urlLabel: "dev-null.sh",
    handleLabel: "dev-null.sh handle",
    handlePlaceholder: "yourname",
    handleHint: "Your username on dev-null.sh.",
    summary: "Text up to 4,000 chars and up to 3 images.",
    steps: ["Sign in at dev-null.sh in your browser."],
    defaultBrowser: "chrome",
  },
  linkedin: {
    url: "https://www.linkedin.com/",
    urlLabel: "linkedin.com",
    handleLabel: "LinkedIn profile name",
    handlePlaceholder: "your-name",
    handleHint: "The NAME from your profile URL: linkedin.com/in/NAME.",
    summary: "Text up to 3,000 chars, up to 4 images, or 1 video.",
    steps: [
      "Sign in at linkedin.com in your browser.",
      "Open your profile page and copy the NAME part of linkedin.com/in/NAME.",
    ],
    defaultBrowser: "chrome",
  },
  threads: {
    url: "https://www.threads.com/",
    urlLabel: "threads.com",
    handleLabel: "Threads handle",
    handlePlaceholder: "yourname",
    handleHint: "Your Threads username without the @.",
    summary: "Text up to 500 chars, up to 4 images, or 1 video.",
    steps: [
      "Sign in directly at threads.com (an Instagram-only sign-in or old threads.net cookies will not work).",
    ],
    defaultBrowser: "chrome",
  },
  instagram: {
    url: "https://www.instagram.com/",
    urlLabel: "instagram.com",
    handleLabel: "Instagram username",
    handlePlaceholder: "yourname",
    handleHint: "Your username from instagram.com/USERNAME, without the @.",
    summary: "Posts 1 video as a Reel (up to 3 min, caption up to 2,200 chars).",
    steps: [
      "Sign in at instagram.com in Chrome (macOS) or Firefox and check which account is active.",
      "Make sure no login challenge or 2FA prompt is pending on instagram.com.",
    ],
    defaultBrowser: "chrome",
  },
  youtube: {
    url: "https://www.youtube.com/",
    urlLabel: "youtube.com",
    handleLabel: "YouTube channel handle",
    handlePlaceholder: "yourchannel",
    handleHint: "Your channel's @handle from youtube.com/@HANDLE, without the @.",
    summary: "Posts 1 video (Shorts when vertical/square, up to 3 min). Requires a dedicated Firefox profile.",
    steps: [
      "In Firefox, open about:profiles, click Create a New Profile (e.g. \"Postslop YouTube\"), and launch it.",
      "Sign in at youtube.com in that new profile and switch to the channel you want to post to.",
      "Copy that profile's Root Directory from about:profiles into the Profile field below.",
      "After running the import command, quit that Firefox profile and do not open it again (do not sign out).",
    ],
    defaultBrowser: "firefox",
  },
};

function stateOf(account?: Account, missing = false): State {
  if (missing) return "missing";
  if (!account) return "checking";
  if (!account.connected) return "missing";
  if (!account.enabled) return "off";
  if (account.checking) return "checking";
  return account.available ? "ready" : "attention";
}

function formatDuration(seconds: number): string {
  const minutes = Math.floor(seconds / 60);
  const rest = seconds % 60;
  if (minutes === 0) return `${rest}s`;
  return rest === 0 ? `${minutes}m` : `${minutes}m ${rest}s`;
}

function shellArg(value: string): string {
  return /^[A-Za-z0-9._:/=@+-]+$/.test(value) ? value : `"${value.replace(/(["\\$`])/g, "\\$1")}"`;
}

const isLocal = () => ["localhost", "127.0.0.1", "[::1]"].includes(window.location.hostname);

// The command that imports a site's session from this browser's machine into this server.
function buildSetupCommand(options: { platform?: Platform; handle?: string; browser?: Browser; profile?: string } = {}): string {
  const args: string[] = [];
  if (options.platform) args.push(options.platform);
  const handle = options.handle?.trim().replace(/^@/, "");
  if (options.platform && handle) args.push(`--${options.platform}=${shellArg(handle)}`);
  if (options.browser === "firefox") args.push("--browser=firefox");
  const profile = options.profile?.trim();
  if (profile) args.push(`--profile=${shellArg(profile)}`);

  if (isLocal()) {
    return args.length ? `composer accounts:import -- ${args.join(" ")}` : "composer accounts:import";
  }
  const remoteArgs = [...args, `--to=${window.location.origin}`];
  if (storedToken()) remoteArgs.push("--token=YOUR_TOKEN");
  return `cpx bangnokia/postslop setup ${remoteArgs.join(" ")}`;
}

interface AddFlowState {
  platform: Platform;
  handle: string;
  browser: Browser;
  profile: string;
  refreshing?: AccountId;
}

export function AccountsPage({ accounts }: { accounts: AccountState }) {
  const [busy, setBusy] = useState<AccountId>();
  const [error, setError] = useState<string>();
  const [addFlow, setAddFlow] = useState<AddFlowState>();
  const panelRef = useRef<HTMLElement>(null);
  const changing = accounts.checking || busy !== undefined;
  const listing = accounts.accounts;

  function openAddFlow(platform: Platform = "instagram", handle = "", refreshing?: AccountId) {
    setAddFlow({
      platform,
      handle: handle.replace(/^@/, ""),
      browser: SITE_GUIDES[platform].defaultBrowser,
      profile: "",
      refreshing,
    });
    requestAnimationFrame(() => panelRef.current?.scrollIntoView({ behavior: "smooth", block: "nearest" }));
  }

  // The server answers at once and checks the account on its queue; the account list polls for the result.
  async function check(id: AccountId) {
    setBusy(id);
    setError(undefined);
    try {
      accounts.replaceAccount(await api.checkAccount(id));
    } catch (reason) {
      setError(`${destinationName(id)}: ${(reason as Error).message}`);
    } finally {
      setBusy(undefined);
    }
  }

  async function change(id: AccountId, action: () => Promise<Accounts>) {
    setBusy(id);
    setError(undefined);
    try {
      accounts.replace(await action());
    } catch (reason) {
      setError((reason as Error).message);
    } finally {
      setBusy(undefined);
    }
  }

  // Every account, by site; a site without any says how to add one. Until the accounts are known, one card per site.
  const cards = PLATFORMS.flatMap((platform): { key: string; platform: Platform; account?: Account; missing: boolean }[] => {
    const own = listing?.accounts.filter((account) => account.platform === platform) ?? [];
    return own.length ? own.map((account) => ({ key: account.id, platform, account, missing: false })) : [{ key: platform, platform, missing: Boolean(listing) }];
  });

  return (
    <>
      <PageHeader title="Accounts">
        <button
          type="button"
          className="btn btn-primary"
          onClick={() => {
            const firstMissing = PLATFORMS.find((p) => !(listing?.accounts.some((a) => a.platform === p)));
            openAddFlow(firstMissing ?? "instagram");
          }}
        >
          <Icon name="plus" /> Add account
        </button>
        <button type="button" className="btn btn-secondary" disabled={changing} onClick={accounts.refresh}>
          <Icon name="refresh" /> {accounts.checking ? "Checking…" : "Check all"}
        </button>
      </PageHeader>
      <div className="page-body page-body-narrow">
        {(accounts.error || error) && <p className="error-text">{error ?? accounts.error}</p>}
        {addFlow && (
          <AddAccountPanel
            ref={panelRef}
            flow={addFlow}
            existingCount={listing?.accounts.filter((a) => a.platform === addFlow.platform).length ?? 0}
            checking={accounts.checking}
            onChange={setAddFlow}
            onRefresh={accounts.refresh}
            onClose={() => setAddFlow(undefined)}
          />
        )}
        <ul className="account-grid">
          {cards.map(({ key, platform, account, missing }) => {
            const state = stateOf(account, missing);
            const handle = account?.handle?.replace(/^@/, "");
            const name = account ? destinationName(account.id) : PLATFORM_NAMES[platform];
            const guide = SITE_GUIDES[platform];
            return (
              <li key={key} className="card account-card" data-state={state}>
                <div className="account-head">
                  <PlatformIcon platform={platform} size={28} />
                  <div>
                    <strong>{PLATFORM_NAMES[platform]}</strong>
                    <span className="muted">{handle ? `@${handle}` : missing || account ? "No account" : "Checking…"}</span>
                  </div>
                  {account?.connected ? (
                    <label className="switch" title={account.enabled ? "Turn off" : "Turn on"}>
                      <input type="checkbox" role="switch" checked={account.enabled} disabled={changing} onChange={(event) => change(account.id, () => api.setAccount(account.id, event.target.checked))} />
                      <span className="visually-hidden">Use {name}</span>
                    </label>
                  ) : null}
                </div>
                <span className="account-state" data-state={state}>
                  <span className="status-dot" data-state={state} />
                  {STATE_LABELS[state]}
                </span>
                {state === "attention" && <p className="account-reason">{account?.reason ?? "Session unavailable."}</p>}
                {state === "off" && <p className="account-reason">Turned off: not offered in the composer and never published to. Its session is kept.</p>}
                {state === "missing" && (
                  <>
                    <p className="account-reason">{guide.summary}</p>
                    <div className="account-actions">
                      <button type="button" className="btn btn-secondary btn-sm" onClick={() => openAddFlow(platform)}>
                        <Icon name="plus" size={14} /> Connect {PLATFORM_NAMES[platform]}
                      </button>
                    </div>
                  </>
                )}
                {account?.detail && state === "attention" && (
                  <details className="account-detail">
                    <summary>Check details</summary>
                    <code>{account.detail}</code>
                  </details>
                )}
                {account?.connected && (
                  <dl className="account-session">
                    {account.importedAt && <div><dt>Session imported</dt><dd>{when(account.importedAt)}{account.source ? ` from ${account.source}` : ""}</dd></div>}
                    {account.checkedAt && <div><dt>Last checked</dt><dd>{when(account.checkedAt)}</dd></div>}
                  </dl>
                )}
                {state === "attention" && account && (
                  <div className="account-reason">
                    <button type="button" className="btn btn-secondary btn-sm" onClick={() => openAddFlow(platform, handle ?? "", account.id)}>
                      <Icon name="refresh" size={14} /> Refresh browser session
                    </button>
                  </div>
                )}
                {account?.connected && (
                  <dl className="account-limits">
                    <div>
                      <dt>Characters</dt>
                      <dd>{account.textLimit}</dd>
                    </div>
                    {account.maxImages > 0 && (
                      <div>
                        <dt>Images</dt>
                        <dd>{account.maxImages}</dd>
                      </div>
                    )}
                    {account.maxVideoSeconds ? (
                      <div>
                        <dt>Video</dt>
                        <dd>{formatDuration(account.maxVideoSeconds)}</dd>
                      </div>
                    ) : null}
                  </dl>
                )}
                {account?.connected && (
                  <div className="account-actions">
                    <button
                      type="button"
                      className="btn btn-secondary btn-sm"
                      disabled={busy !== undefined || Boolean(account.checking) || !account.enabled}
                      aria-label={`Check ${name}`}
                      title={account.enabled ? "Check only this account" : "Turn on this account to check it"}
                      onClick={() => check(account.id)}
                    >
                      <Icon name="refresh" size={14} /> {account.checking || busy === account.id ? "Checking…" : "Check again"}
                    </button>
                    <button
                      type="button"
                      className="btn btn-ghost btn-sm btn-danger"
                      disabled={changing}
                      onClick={() => {
                        if (window.confirm(`Remove ${name}? Its saved session is deleted and it leaves its groups; its posts stay in the history.`)) change(account.id, () => api.removeAccount(account.id));
                      }}
                    >
                      <Icon name="trash" size={14} /> Remove
                    </button>
                  </div>
                )}
              </li>
            );
          })}
        </ul>
        <Groups accounts={accounts} />
        <section className="card setup-card">
          <div className="setup-card-head">
            <div>
              <h2>How account connections work</h2>
              <p>
                Postslop uses the sessions you are already signed in with in Chrome (macOS) or Firefox — no API keys needed. A site can hold multiple accounts by signing into each in a separate browser profile.
              </p>
            </div>
            <button type="button" className="btn btn-secondary btn-sm" onClick={() => openAddFlow("instagram")}>
              <Icon name="plus" size={14} /> Add account
            </button>
          </div>
          {!isLocal() && (
            <p className="muted">
              From your computer, the remote client uses <code>cpx</code> and PHP 8.2+ (with curl, OpenSSL, PDO SQLite and iconv; no Python or Node). Sessions are sent straight to this server over <code>--to</code> and are never saved locally.
            </p>
          )}
        </section>
      </div>
    </>
  );
}

interface AddAccountPanelProps {
  ref: React.RefObject<HTMLElement | null>;
  flow: AddFlowState;
  existingCount: number;
  checking: boolean;
  onChange: (next: AddFlowState) => void;
  onRefresh: () => void;
  onClose: () => void;
}

function AddAccountPanel({ ref, flow, existingCount, checking, onChange, onRefresh, onClose }: AddAccountPanelProps) {
  const [copied, setCopied] = useState(false);
  const guide = SITE_GUIDES[flow.platform];
  const addingSecond = !flow.refreshing && existingCount > 0;
  const command = buildSetupCommand({
    platform: flow.platform,
    handle: flow.handle,
    browser: flow.browser,
    profile: flow.profile,
  });

  useEffect(() => {
    setCopied(false);
  }, [command]);

  async function copyCommand() {
    try {
      await navigator.clipboard.writeText(command);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2000);
    } catch {
      // Clipboard API unavailable; user can select the command text directly.
    }
  }

  return (
    <section ref={ref} className="card add-account-panel" aria-labelledby="add-account-title">
      <div className="add-account-head">
        <div>
          <h2 id="add-account-title">
            {flow.refreshing ? `Refresh ${destinationName(flow.refreshing)}` : `Connect ${PLATFORM_NAMES[flow.platform]}`}
          </h2>
          <p className="muted">{guide.summary}</p>
        </div>
        <button type="button" className="btn btn-ghost btn-icon btn-sm" aria-label="Close" onClick={onClose}>
          <Icon name="close" />
        </button>
      </div>

      {!flow.refreshing && (
        <div className="add-step">
          <span className="label">1. Choose a site</span>
          <div className="site-picker" role="radiogroup" aria-label="Social site">
            {PLATFORMS.map((platform) => (
              <button
                key={platform}
                type="button"
                role="radio"
                aria-checked={flow.platform === platform}
                className="site-pill"
                onClick={() =>
                  onChange({
                    ...flow,
                    platform,
                    handle: "",
                    browser: SITE_GUIDES[platform].defaultBrowser,
                    profile: "",
                  })
                }
              >
                <PlatformIcon platform={platform} size={18} />
                {PLATFORM_NAMES[platform]}
              </button>
            ))}
          </div>
        </div>
      )}

      <div className="add-step">
        <span className="label">{flow.refreshing ? "1." : "2."} Sign in in your browser</span>
        <ol className="add-instructions">
          {guide.steps.map((step, index) => (
            <li key={index}>{step}</li>
          ))}
        </ol>
        <p className="add-link-row">
          <a href={guide.url} target="_blank" rel="noreferrer" className="btn btn-secondary btn-sm">
            <Icon name="external" size={14} /> Open {guide.urlLabel}
          </a>
        </p>
        {addingSecond && (
          <p className="add-callout">
            <strong>Adding another {PLATFORM_NAMES[flow.platform]} account:</strong> Sign in using a <strong>separate browser profile</strong> instead of signing out — signing out usually ends the session Postslop already saved.
          </p>
        )}
      </div>

      <div className="add-step">
        <span className="label">{flow.refreshing ? "2." : "3."} Configure the import command</span>
        <div className="add-fields">
          <div>
            <label className="add-field-label" htmlFor="add-handle">
              {guide.handleLabel} <span className="muted">(optional)</span>
            </label>
            <input
              id="add-handle"
              className="input"
              value={flow.handle}
              placeholder={guide.handlePlaceholder}
              disabled={Boolean(flow.refreshing)}
              onChange={(event) => onChange({ ...flow, handle: event.target.value.replace(/^@/, "") })}
            />
            <p className="group-hint">{guide.handleHint} Leave blank to be prompted in the terminal.</p>
          </div>

          <div>
            <span className="add-field-label">Browser</span>
            <div className="segmented" role="radiogroup" aria-label="Browser">
              <button
                type="button"
                role="radio"
                aria-checked={flow.browser === "chrome"}
                onClick={() => onChange({ ...flow, browser: "chrome" })}
              >
                Chrome (macOS)
              </button>
              <button
                type="button"
                role="radio"
                aria-checked={flow.browser === "firefox"}
                onClick={() => onChange({ ...flow, browser: "firefox" })}
              >
                Firefox (macOS / Linux)
              </button>
            </div>
            {flow.platform === "youtube" && flow.browser === "chrome" && (
              <p className="group-hint" data-error="true">
                Chrome binds Google cookies to your device, so YouTube on a server requires Firefox.
              </p>
            )}
          </div>

          <div>
            <label className="add-field-label" htmlFor="add-profile">
              Browser profile <span className="muted">{flow.platform === "youtube" || addingSecond ? "(recommended)" : "(optional)"}</span>
            </label>
            <input
              id="add-profile"
              className="input"
              value={flow.profile}
              placeholder={flow.browser === "firefox" ? "/path/to/firefox/profile" : "Profile 2"}
              onChange={(event) => onChange({ ...flow, profile: event.target.value })}
            />
            <p className="group-hint">
              {flow.browser === "firefox"
                ? "Leave blank for default profile, or paste the Root Directory from about:profiles."
                : "Leave blank for Chrome's last used profile, or enter a folder name like Profile 2."}
            </p>
          </div>
        </div>
      </div>

      <div className="add-step">
        <span className="label">{flow.refreshing ? "3." : "4."} Run this command on your computer</span>
        <div className="command-box">
          <pre>
            <code>{command}</code>
          </pre>
          <button type="button" className="btn btn-secondary btn-sm command-copy" onClick={copyCommand}>
            <Icon name={copied ? "check" : "clipboard"} size={14} /> {copied ? "Copied" : "Copy"}
          </button>
        </div>
        <p className="group-hint">
          {isLocal()
            ? "Run from the repository root. On macOS, click Allow if asked for \"Chrome Safe Storage\"."
            : storedToken()
              ? "Replace YOUR_TOKEN with this server's POSTSLOP_TOKEN (or export POSTSLOP_REMOTE_TOKEN first and omit --token)."
              : "Requires cpx and PHP 8.2+. Sessions go directly to this server and are never saved locally."}
        </p>
      </div>

      <div className="add-account-footer">
        <span className="muted">Finished running the command?</span>
        <button type="button" className="btn btn-primary btn-sm" disabled={checking} onClick={onRefresh}>
          <Icon name="refresh" size={14} /> {checking ? "Checking…" : "Refresh accounts"}
        </button>
      </div>
    </section>
  );
}

// Named sets of accounts, at most one per site, that the composer fills its destinations with.
function Groups({ accounts }: { accounts: AccountState }) {
  const listing = accounts.accounts;
  // The group being written: a new one, or an existing one (named by editing) whose accounts change.
  const [form, setForm] = useState<{ name: string; accounts: AccountId[]; editing?: string }>();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string>();
  if (!listing) return null;

  async function run(action: () => Promise<{ groups: Accounts["groups"] }>, after?: () => void) {
    setBusy(true);
    setError(undefined);
    try {
      accounts.replaceGroups((await action()).groups);
      after?.();
    } catch (reason) {
      setError((reason as Error).message);
    } finally {
      setBusy(false);
    }
  }

  const name = form?.editing ?? form?.name.trim() ?? "";
  const taken = Boolean(form && !form.editing && listing.groups.some((group) => group.name === name));
  const invalid = Boolean(form && name !== "" && !GROUP_NAME.test(name));

  return (
    <section className="card groups-card" aria-labelledby="groups-title">
      <div className="groups-head">
        <div>
          <h2 id="groups-title">Groups</h2>
          <p className="muted">A group names a set of accounts, at most one per site, to post to together. Pick it in the composer.</p>
        </div>
        {!form && (
          <button
            type="button"
            className="btn btn-secondary btn-sm"
            disabled={busy || listing.accounts.length === 0}
            onClick={() => {
              setError(undefined);
              setForm({ name: "", accounts: [] });
            }}
          >
            <Icon name="plus" size={14} /> New group
          </button>
        )}
      </div>
      {error && <p className="error-text">{error}</p>}
      {listing.groups.length === 0 && !form && <p className="muted">{listing.accounts.length ? "No groups yet." : "Add an account to make a group."}</p>}
      {listing.groups.length > 0 && (
        <ul className="group-list">
          {listing.groups.map((group) => (
            <li key={group.name} className="group-row" data-editing={form?.editing === group.name}>
              <strong className="group-name">{group.name}</strong>
              <span className="group-accounts">
                {group.accounts.map((id) => (
                  <span key={id} className="group-account" title={destinationName(id)}>
                    <PlatformIcon platform={siteOf(id)} size={14} />
                    {handleOf(id) ? `@${handleOf(id)}` : PLATFORM_NAMES[siteOf(id)]}
                  </span>
                ))}
              </span>
              <span className="group-actions">
                <button
                  type="button"
                  className="btn btn-ghost btn-sm"
                  disabled={busy || form?.editing === group.name}
                  onClick={() => {
                    setError(undefined);
                    setForm({ name: group.name, accounts: group.accounts, editing: group.name });
                  }}
                >
                  <Icon name="edit" size={14} /> Edit
                </button>
                <button
                  type="button"
                  className="btn btn-ghost btn-sm btn-danger"
                  disabled={busy}
                  onClick={() => {
                    if (window.confirm(`Delete the group ${group.name}? Its accounts and their posts stay.`)) run(() => api.removeGroup(group.name), () => form?.editing === group.name && setForm(undefined));
                  }}
                >
                  <Icon name="trash" size={14} /> Delete
                </button>
              </span>
            </li>
          ))}
        </ul>
      )}
      {form && (
        <form
          className="group-form"
          onSubmit={(event) => {
            event.preventDefault();
            run(() => api.saveGroup(name, form.accounts), () => setForm(undefined));
          }}
        >
          <div>
            <label className="label" htmlFor="group-name">
              {form.editing ? `Group ${form.editing}` : "Name"}
            </label>
            {!form.editing && (
              <>
                <input id="group-name" className="input" value={form.name} placeholder="my-product" maxLength={40} autoFocus disabled={busy} onChange={(event) => setForm({ ...form, name: event.target.value.toLowerCase() })} />
                <p className="group-hint" data-error={taken || invalid}>
                  {taken ? "A group has this name already. Edit that group instead." : "Lowercase letters, numbers and hyphens, up to 40 characters."}
                </p>
              </>
            )}
          </div>
          <fieldset className="destinations">
            <legend className="label">Accounts, one per site</legend>
            {listing.accounts.map((account) => (
              <label className="destination" key={account.id}>
                <input type="checkbox" checked={form.accounts.includes(account.id)} disabled={busy} onChange={(event) => setForm({ ...form, accounts: withAccount(form.accounts, account.id, event.target.checked) })} />
                <PlatformIcon platform={account.platform} />
                <span className="destination-name">
                  {PLATFORM_NAMES[account.platform]}
                  <small>
                    @{account.handle?.replace(/^@/, "") ?? handleOf(account.id)}
                    {usable(account) ? "" : account.connected ? " · Turned off" : " · Not connected"}
                  </small>
                </span>
                <span className="checkbox" aria-hidden="true">
                  <Icon name="check" size={12} />
                </span>
              </label>
            ))}
          </fieldset>
          <div className="group-form-actions">
            <button
              type="button"
              className="btn btn-ghost btn-sm"
              disabled={busy}
              onClick={() => {
                setForm(undefined);
                setError(undefined);
              }}
            >
              Cancel
            </button>
            <button type="submit" className="btn btn-primary btn-sm" disabled={busy || name === "" || invalid || taken || form.accounts.length === 0}>
              {busy ? "Saving…" : form.editing ? "Save group" : "Create group"}
            </button>
          </div>
        </form>
      )}
    </section>
  );
}
