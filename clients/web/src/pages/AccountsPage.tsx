import { useState } from "react";
import { api, destinationName, GROUP_NAME, handleOf, PLATFORMS, PLATFORM_NAMES, siteOf, storedToken, withAccount, type Account, type AccountId, type Accounts, type Platform } from "../api";
import { Icon } from "../components/icons";
import { when } from "../compose";
import { PageHeader } from "../shell";
import { PlatformIcon, usable, type AccountState } from "../ui";

type State = "checking" | "ready" | "attention" | "off" | "missing";

const STATE_LABELS: Record<State, string> = { checking: "Checking", ready: "Ready", attention: "Needs attention", off: "Off", missing: "Not connected" };

function stateOf(account?: Account, missing = false): State {
  if (missing) return "missing";
  if (!account) return "checking";
  if (!account.connected) return "missing";
  if (!account.enabled) return "off";
  return account.available ? "ready" : "attention";
}

const isLocal = () => ["localhost", "127.0.0.1", "[::1]"].includes(window.location.hostname);

// The command that imports a site's session from this browser's machine into this server, with any extra options.
function setupCommand(platform?: Platform, options = "") {
  const site = platform ? ` ${platform}` : "";
  const extra = options ? ` ${options}` : "";
  if (isLocal()) return `composer accounts:import --${site}${extra}`;
  return `cpx bangnokia/postslop setup${site}${extra} --to=${window.location.origin}${storedToken() ? " --token=YOUR_TOKEN" : ""}`;
}

export function AccountsPage({ accounts }: { accounts: AccountState }) {
  const [busy, setBusy] = useState<AccountId>();
  const [checking, setChecking] = useState<Set<AccountId>>(new Set());
  const [error, setError] = useState<string>();
  const changing = accounts.checking || busy !== undefined || checking.size > 0;
  const listing = accounts.accounts;

  async function check(id: AccountId) {
    setChecking((current) => new Set(current).add(id));
    setError(undefined);
    try {
      accounts.replaceAccount(await api.checkAccount(id));
    } catch (reason) {
      setError(`${destinationName(id)}: ${(reason as Error).message}`);
    } finally {
      setChecking((current) => {
        const next = new Set(current);
        next.delete(id);
        return next;
      });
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
        <button type="button" className="btn btn-secondary" disabled={changing} onClick={accounts.refresh}>
          <Icon name="refresh" /> {accounts.checking ? "Checking…" : "Check all"}
        </button>
      </PageHeader>
      <div className="page-body page-body-narrow">
        {(accounts.error || error) && <p className="error-text">{error ?? accounts.error}</p>}
        <ul className="account-grid">
          {cards.map(({ key, platform, account, missing }) => {
            const state = stateOf(account, missing);
            const handle = account?.handle?.replace(/^@/, "");
            const name = account ? destinationName(account.id) : PLATFORM_NAMES[platform];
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
                  <div className="account-reason">
                    Sign in to {PLATFORM_NAMES[platform]} in Chrome or Firefox, then run:
                    <pre>
                      <code>{setupCommand(platform, handle ? `--${platform}=${handle}` : "")}</code>
                    </pre>
                  </div>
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
                {state === "attention" && (
                  <details className="account-reason">
                    <summary>Refresh browser session</summary>
                    <p>Sign in as {handle ? `@${handle}` : "your intended account"} in Chrome or Firefox, in the profile you imported it from, then run on your computer:</p>
                    <pre><code>{setupCommand(platform, handle ? `--${platform}=${handle}` : "")}</code></pre>
                  </details>
                )}
                {account?.connected && (
                  <dl className="account-limits">
                    <div>
                      <dt>Characters</dt>
                      <dd>{account.textLimit}</dd>
                    </div>
                    <div>
                      <dt>Images</dt>
                      <dd>{account.maxImages}</dd>
                    </div>
                  </dl>
                )}
                {account?.connected && (
                  <div className="account-actions">
                    <button
                      type="button"
                      className="btn btn-secondary btn-sm"
                      disabled={accounts.checking || busy !== undefined || checking.has(account.id) || !account.enabled}
                      aria-label={`Check ${name}`}
                      title={account.enabled ? "Check only this account" : "Turn on this account to check it"}
                      onClick={() => check(account.id)}
                    >
                      <Icon name="refresh" size={14} /> {checking.has(account.id) ? "Checking…" : "Check again"}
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
          <h2>Connect or refresh accounts</h2>
          <p>Postslop uses the sessions you are already signed in with in Chrome or Firefox. It needs no API keys. Check which account is signed in on each site, then run on your computer:</p>
          <pre>
            <code>{setupCommand()}</code>
          </pre>
          <p className="muted">
            Name a site, such as <code>setup x</code>, to import only that one. It reads Chrome (add <code>--browser=firefox</code> for Firefox), asks for each handle, and refuses a session that belongs to another account.
            {!isLocal()
              ? <> The client needs cpx and PHP with curl, OpenSSL, PDO SQLite and iconv. No Python or Node is needed. With <code>--to</code> the sessions go straight to this server instead of being saved on your computer.</>
              : <> Run the Composer command from the repository root.</>}
          </p>
          <p>
            A site can hold several accounts, such as your own X account and a product's. To add another, sign in to it in a separate browser profile rather than signing out, which usually ends the session already saved, then import it from that profile:
          </p>
          <pre>
            <code>{setupCommand("x", '--x=HANDLE --profile="Profile 2"')}</code>
          </pre>
        </section>
      </div>
    </>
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
