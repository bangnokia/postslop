// The types of /api/v1, as docs/api.md describes them.

export type Platform = "x" | "bluesky" | "dev-null" | "linkedin" | "threads" | "instagram" | "youtube";
export const PLATFORMS: Platform[] = ["x", "bluesky", "dev-null", "linkedin", "threads", "instagram", "youtube"];
// Sites that take only a video, posted as a Reel; a new post leaves them unticked.
export const VIDEO_ONLY: Platform[] = ["instagram", "youtube"];
export const PLATFORM_NAMES: Record<Platform, string> = { x: "X", bluesky: "Bluesky", "dev-null": "dev-null.sh", linkedin: "LinkedIn", threads: "Threads", instagram: "Instagram", youtube: "YouTube" };

// An account's ID: its site and its handle in lowercase, such as "x:example". A post written before its site held
// an account names only the bare site, such as "x".
export type AccountId = string;

export const siteOf = (id: AccountId) => id.split(":", 1)[0] as Platform;
export const handleOf = (id: AccountId): string | undefined => (id.includes(":") ? id.slice(id.indexOf(":") + 1) : undefined);

// Destinations in the order of the sites.
export const bySite = (ids: AccountId[]) => [...ids].sort((a, b) => PLATFORMS.indexOf(siteOf(a)) - PLATFORMS.indexOf(siteOf(b)));

// Destinations with one account picked or unpicked. Picking replaces any other account of its site: a post goes to
// each site from one account, and a group holds one per site.
export function withAccount(ids: AccountId[], id: AccountId, on: boolean): AccountId[] {
  const rest = ids.filter((other) => other !== id && (!on || siteOf(other) !== siteOf(id)));
  return on ? bySite([...rest, id]) : rest;
}

// "X @example" for an account, or just "X" for a bare site.
export function destinationName(id: AccountId): string {
  const handle = handleOf(id);
  const site = PLATFORM_NAMES[siteOf(id)] ?? siteOf(id);
  return handle ? `${site} @${handle}` : site;
}

export type PostStatus = "draft" | "scheduled" | "queued" | "publishing" | "published" | "partial" | "failed" | "unknown";

// Handed to the server's queue and not settled yet: worth checking again shortly.
export const inFlight = (post: Post) => post.status === "queued" || post.status === "publishing";

// The account a post's site goes to: its result's once known, else the post's own; a bare site for older posts.
export const accountOf = (post: Post, platform: Platform): AccountId =>
  post.results.find((result) => result.platform === platform)?.account ?? post.accounts?.find((id) => siteOf(id) === platform) ?? platform;

// The post's destinations, one per site, in the post's order.
export const postAccounts = (post: Post): AccountId[] => post.platforms.map((platform) => accountOf(post, platform));

// What happened on each site, naming the ones that need attention and why: "Published to X @example, Bluesky
// @example.test. LinkedIn @example failed: LinkedIn could not be reached. No post was submitted."
export function outcome(post: Post): string {
  const name = (result: Result) => destinationName(accountOf(post, result.platform));
  const published = post.results.filter((result) => result.status === "published").map(name);
  const problems = post.results
    .filter((result) => result.status === "failed" || result.status === "unknown")
    .map((result) => `${name(result)} ${result.status === "failed" ? "failed" : "is unknown, check it before posting again"}: ${result.error ?? "no reason given."}`);
  return [published.length ? `Published to ${published.join(", ")}.` : "", ...problems].filter(Boolean).join(" ");
}

// Where a post sits on the calendar: when it went out, else when it is due, else when it was last tried.
export const postTime = (post: Post) => post.publishedAt ?? post.scheduledAt ?? post.updatedAt;

export interface Account {
  id: AccountId;
  platform: Platform;
  label: string;
  // Turned on in Postslop; a turned-off account keeps its session but is not offered or published to.
  enabled: boolean;
  // Has a saved browser session.
  connected: boolean;
  available: boolean;
  handle?: string;
  reason?: string;
  // What went wrong underneath the reason, such as the background browser's own error.
  detail?: string;
  checkedAt?: string | null;
  // Being checked in the background; until then the fields above are from the last check, if any.
  checking?: boolean;
  importedAt?: string | null;
  source?: string | null;
  maxImages: number;
  textLimit: number;
  // The longest video this site takes, in seconds; null when it takes no videos. Older servers leave it out.
  maxVideoSeconds?: number | null;
}

// A site, with its limits and its accounts' IDs. A site without accounts is not connected and says how to add one.
// (It also carries the status of its latest account for older clients; read accounts instead.)
export interface Site {
  id: Platform;
  label: string;
  accounts: AccountId[];
  connected?: boolean;
  reason?: string;
  maxImages: number;
  textLimit: number;
  maxVideoSeconds?: number | null;
}

// A named set of accounts, at most one per site, that a post can go to together.
export interface Group {
  name: string;
  accounts: AccountId[];
}

export const GROUP_NAME = /^[a-z0-9][a-z0-9-]{0,39}$/;

export interface Accounts {
  // Every account, by site and then by handle.
  accounts: Account[];
  platforms: Site[];
  groups: Group[];
  limits: { maxImages: number; maxImageBytes: number; maxVideoBytes?: number };
  publishingEnabled: boolean;
}

export interface Result {
  platform: Platform;
  // The account it was sent from, once known; posts sent before a site could hold several accounts have none.
  account?: AccountId;
  // Waiting on its site's queue, then being sent, until the site answers.
  status: "queued" | "sending" | "published" | "failed" | "unknown";
  url?: string;
  error?: string;
}

export interface StoredImage {
  id: string;
  mimeType: string;
  width: number;
  height: number;
  alt: string;
}

// A post carries images or one video, never both.
export interface StoredVideo {
  id: string;
  mimeType: string;
  width: number;
  height: number;
  alt: string;
}

export interface Post {
  id: string;
  status: PostStatus;
  text: string;
  // The post's sites, and the account it goes to on each in the same order.
  platforms: Platform[];
  accounts: AccountId[];
  images: StoredImage[];
  // Older servers leave this out.
  video?: StoredVideo | null;
  results: Result[];
  scheduledAt: string | null;
  publishedAt: string | null;
  createdAt: string;
  updatedAt: string;
}

export interface NewImage {
  data: string;
  mimeType: string;
  alt: string;
}

// The video's bytes as base64, unchanged: the browser never recompresses a video.
export interface NewVideo {
  data: string;
  mimeType: string;
  alt: string;
}

export interface PostInput {
  requestId?: string;
  text: string;
  // At most one per site.
  accounts: AccountId[];
  images: NewImage[];
  video?: NewVideo;
  mode: "now" | "draft" | "schedule";
  scheduledAt?: string;
}

export class ApiError extends Error {
  constructor(
    message: string,
    readonly code: string,
    readonly status: number,
  ) {
    super(message);
  }
}

// The access token is the password of this Postslop: kept in this browser after signing in.
const TOKEN_KEY = "postslop-token";

export function storedToken(): string {
  try {
    return localStorage.getItem(TOKEN_KEY) ?? "";
  } catch {
    return "";
  }
}

export function signIn(token: string) {
  localStorage.setItem(TOKEN_KEY, token);
}

export function signOut() {
  try {
    localStorage.removeItem(TOKEN_KEY);
  } catch {
    // Nothing was stored.
  }
  window.location.reload();
}

const headers = () => ({ Authorization: `Bearer ${storedToken()}` });

async function call<T>(method: string, path: string, body?: unknown): Promise<T> {
  let response: Response;
  try {
    response = await fetch(`/api/v1${path}`, {
      method,
      headers: {
        ...headers(),
        Accept: "application/json",
        ...(body === undefined ? {} : { "Content-Type": "application/json" }),
      },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    throw new ApiError("Postslop is not reachable. Start it with: postslop start", "offline", 0);
  }
  if (response.status === 401) signOut();
  if (response.status === 204) return undefined as T;
  const data = await response.json().catch(() => null);
  if (!response.ok) {
    throw new ApiError(data?.error?.message ?? `Request failed (HTTP ${response.status}).`, data?.error?.code ?? "error", response.status);
  }
  return data as T;
}

// Posts to one account, or to any account of a group.
export interface PostFilter {
  account?: AccountId;
  group?: string;
}

const accountPath = (id: AccountId) => `/accounts/${encodeURIComponent(id)}`;
const groupPath = (name: string) => `/groups/${encodeURIComponent(name)}`;

export const api = {
  accounts: (refresh = false) => call<Accounts>("GET", `/accounts${refresh ? "?refresh=1" : ""}`),
  checkAccount: (id: AccountId) => call<Account>("POST", `${accountPath(id)}/check`, {}),
  setAccount: (id: AccountId, enabled: boolean) => call<Accounts>("PATCH", accountPath(id), { enabled }),
  removeAccount: (id: AccountId) => call<Accounts>("DELETE", accountPath(id)),
  // Creates the group or replaces its accounts.
  saveGroup: (name: string, accounts: AccountId[]) => call<{ groups: Group[] }>("PUT", groupPath(name), { accounts }),
  removeGroup: (name: string) => call<{ groups: Group[] }>("DELETE", groupPath(name)),
  posts: (status: PostStatus[] = [], before?: string, limit = 20, filter: PostFilter = {}) => {
    const query = new URLSearchParams({ limit: String(limit) });
    if (status.length) query.set("status", status.join(","));
    if (before) query.set("before", before);
    if (filter.account) query.set("account", filter.account);
    if (filter.group) query.set("group", filter.group);
    return call<{ posts: Post[]; next: string | null }>("GET", `/posts?${query}`);
  },
  // Posts on the calendar from one time up to another, soonest first; drafts are left out.
  between: (from: Date, to: Date) => call<{ posts: Post[] }>("GET", `/posts?${new URLSearchParams({ from: from.toISOString(), to: to.toISOString() })}`).then((page) => page.posts),
  post: (id: string) => call<Post>("GET", `/posts/${id}`),
  create: (input: PostInput) => call<Post>("POST", "/posts", input),
  update: (id: string, input: PostInput) => call<Post>("PUT", `/posts/${id}`, input),
  publish: (id: string) => call<Post>("POST", `/posts/${id}/publish`, {}),
  retry: (id: string) => call<Post>("POST", `/posts/${id}/retry`, {}),
  schedule: (id: string, scheduledAt: string | null) => call<Post>("POST", `/posts/${id}/schedule`, { scheduledAt }),
  remove: (id: string) => call<void>("DELETE", `/posts/${id}`),
  // Images need the token too, so they are fetched rather than linked.
  media: async (id: string) => {
    const response = await fetch(`/api/v1/media/${id}`, { headers: headers() });
    if (!response.ok) throw new ApiError("The image could not be loaded.", "error", response.status);
    return response.blob();
  },
};

// Share clean destination URLs only: https on the publishing sites, without tracking parameters.
export function cleanUrl(value?: string): string | undefined {
  if (!value) return;
  try {
    const url = new URL(value);
    if (url.protocol !== "https:" || !["x.com", "bsky.app", "dev-null.sh", "www.linkedin.com", "www.threads.com", "threads.com", "www.instagram.com", "www.youtube.com", "youtube.com"].includes(url.hostname)) return;
    for (const key of [...url.searchParams.keys()]) if (key.startsWith("utm_")) url.searchParams.delete(key);
    return url.href;
  } catch {
    return;
  }
}
