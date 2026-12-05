import { randomUUID } from "node:crypto";
import {
  chmodSync,
  existsSync,
  mkdirSync,
  readFileSync,
  readdirSync,
  renameSync,
  statSync,
  unlinkSync,
  writeFileSync,
} from "node:fs";
import { dirname, join, resolve } from "node:path";

export const platforms = [
  "x",
  "bluesky",
  "dev-null",
  "linkedin",
  "threads",
  "instagram",
  "youtube",
] as const;
export type Platform = (typeof platforms)[number];
// Sites that take only a video, posted as a Reel; a new post leaves them unticked.
const videoOnly: readonly Platform[] = ["instagram", "youtube"];
const defaultSites = () =>
  platforms.filter((site) => !videoOnly.includes(site));
export const platformNames: Record<Platform, string> = {
  x: "X",
  bluesky: "Bluesky",
  "dev-null": "dev-null.sh",
  linkedin: "LinkedIn",
  threads: "Threads",
  instagram: "Instagram",
  youtube: "YouTube",
};

// Where a post goes: an account's ID, its site and handle in lowercase, such as "x:bangnokia". Drafts saved before a
// site could hold several accounts name only the site, such as "x".
export function siteOf(destination: string): Platform {
  return destination.split(":")[0] as Platform;
}

export function isDestination(value: unknown): value is string {
  if (typeof value !== "string") return false;
  const site = siteOf(value);
  const handle = value.slice(site.length + 1);
  return (
    platforms.includes(site) &&
    (value === site ||
      (/^[a-z0-9._-]{1,100}$/.test(handle) && /[a-z0-9]/.test(handle)))
  );
}

// "X @bangnokia", or only the site's name for a bare site.
export function destinationName(destination: string) {
  const site = siteOf(destination);
  const name = platformNames[site] ?? site;
  return destination === site
    ? name
    : `${name} @${destination.slice(site.length + 1)}`;
}

// A bare site becomes that site's only account; it is dropped when the site has none or several.
export function migrateDestinations(
  destinations: string[],
  accounts: string[],
): string[] {
  return destinations.flatMap((destination) => {
    if (destination !== siteOf(destination)) return [destination];
    const own = accounts.filter((id) => siteOf(id) === destination);
    return own.length === 1 ? own : [];
  });
}

// A post goes to each site once: an account just chosen replaces the one already chosen on its site.
export function onePerSite(chosen: string[], previous: string[]): string[] {
  const latest = new Map<Platform, string>();
  for (const id of [
    ...chosen.filter((id) => previous.includes(id)),
    ...chosen.filter((id) => !previous.includes(id)),
  ])
    latest.set(siteOf(id), id);
  return chosen.filter((id) => latest.get(siteOf(id)) === id);
}

export interface Attachment {
  path: string;
  filename: string;
  mimeType: string;
  bytes: number;
  alt: string;
}

export interface PostResult {
  requestId: string;
  status: "published" | "partial" | "failed" | "unknown";
  results: {
    platform: Platform;
    // The account it was sent from, once known; posts sent before a site could hold several accounts name none.
    account?: string;
    status: "published" | "failed" | "unknown";
    url?: string;
    error?: string;
  }[];
}

export interface Draft {
  requestId: string;
  text: string;
  // Accounts' IDs, at most one per site; bare sites in drafts saved before a site could hold several accounts.
  accounts: string[];
  images: Attachment[];
  // One video, never together with images.
  video?: Attachment;
  submitted: boolean;
  result?: PostResult;
  uncertainty?: string;
  // Where an earlier version was published: accounts, or sites for older drafts.
  previouslyPublished: string[];
  backgroundTask?: {
    id: string;
    operation: "publish" | "check";
    queuedAt: number;
    claimed?: boolean;
  };
}

function validAttachment(item: Attachment) {
  return (
    typeof item?.path === "string" &&
    typeof item.filename === "string" &&
    typeof item.mimeType === "string" &&
    typeof item.alt === "string"
  );
}

// Everything attached to a draft: its images, or its one video.
export function attachmentsOf(draft: Draft): Attachment[] {
  return draft.video ? [...draft.images, draft.video] : draft.images;
}

// A draft worth keeping in Saved Posts: anything written, attached or sent.
export function hasContent(draft: Draft) {
  return Boolean(
    draft.text || draft.images.length || draft.video || draft.submitted,
  );
}

export function newDraft(destinations: string[] = defaultSites()): Draft {
  return {
    requestId: randomUUID(),
    text: "",
    accounts: destinations,
    images: [],
    submitted: false,
    previouslyPublished: [],
  };
}

export function submissionAction(draft: Draft) {
  if (draft.result) {
    if (draft.result.results.some((item) => item.status === "unknown"))
      return "Check Result";
    if (draft.result.results.some((item) => item.status === "failed"))
      return "Retry Failed";
    return "Check Result";
  }
  return draft.submitted ? "Retry Safely" : "Publish";
}

// The account a result went to: as Postslop names it, else as the draft chose it.
export function resultDestination(
  draft: Draft,
  item: PostResult["results"][number],
): string {
  return (
    item.account ??
    draft.accounts.find((id) => siteOf(id) === item.platform) ??
    item.platform
  );
}

// Where a post went, once it has results, or where it goes.
export function destinationsOf(draft: Draft): string[] {
  return draft.result
    ? draft.result.results.map((item) => resultDestination(draft, item))
    : draft.accounts;
}

export function rememberPublished(draft: Draft): string[] {
  return [
    ...new Set([
      ...draft.previouslyPublished,
      ...(draft.result?.results
        .filter((item) => item.status === "published")
        .map((item) => resultDestination(draft, item)) ?? []),
    ]),
  ];
}

export function retryFailed(draft: Draft): Draft {
  if (submissionAction(draft) !== "Retry Failed")
    throw new Error("Check the previous result before retrying.");
  return {
    ...draft,
    requestId: randomUUID(),
    accounts: draft
      .result!.results.filter((item) => item.status === "failed")
      .map((item) => resultDestination(draft, item)),
    submitted: false,
    result: undefined,
    uncertainty: undefined,
    previouslyPublished: rememberPublished(draft),
  };
}

export function validateResult(draft: Draft, result: PostResult) {
  const sites = draft.accounts.map(siteOf);
  if (
    result.requestId !== draft.requestId ||
    !Array.isArray(result.results) ||
    result.results.length !== sites.length ||
    new Set(result.results.map((item) => item.platform)).size !==
      sites.length ||
    !result.results.every(
      (item) =>
        sites.includes(item.platform) &&
        ["published", "failed", "unknown"].includes(item.status) &&
        // A bare site goes from whichever account Postslop picks; a chosen account must be the one named.
        (!item.account ||
          draft.accounts.includes(item.platform) ||
          draft.accounts.includes(item.account)),
    )
  ) {
    throw new Error(
      "The response did not identify every destination for this post. Check Result before retrying.",
    );
  }
}

export function fullyPublished(result: PostResult) {
  return (
    result.status === "published" &&
    result.results.length > 0 &&
    result.results.every((item) => item.status === "published")
  );
}

export function cleanPostURL(value?: string): string | undefined {
  if (!value) return;
  try {
    const url = new URL(value);
    if (
      url.protocol !== "https:" ||
      ![
        "x.com",
        "bsky.app",
        "dev-null.sh",
        "www.linkedin.com",
        "www.threads.com",
        "threads.com",
        "www.instagram.com",
        "www.youtube.com",
        "youtube.com",
      ].includes(url.hostname)
    )
      return;
    for (const key of [...url.searchParams.keys()])
      if (key.startsWith("utm_")) url.searchParams.delete(key);
    return url.href;
  } catch {
    return;
  }
}

// Keep the existing filename so drafts from the former native composer survive migration.
export class DraftStore {
  readonly directory: string;
  readonly path: string;

  constructor(directory: string) {
    this.directory = directory;
    this.path = join(directory, "native-draft.json");
    mkdirSync(directory, { recursive: true, mode: 0o700 });
    chmodSync(directory, 0o700);
  }

  private write(path: string, value: unknown) {
    const temporary = `${path}.${randomUUID()}.tmp`;
    writeFileSync(temporary, JSON.stringify(value), { mode: 0o600 });
    chmodSync(temporary, 0o600);
    renameSync(temporary, path);
  }

  // The last accounts chosen; older versions saved sites, and every site stands for its only account by default.
  preferredAccounts(): string[] {
    const path = join(this.directory, "destinations.json");
    if (!existsSync(path)) return defaultSites();
    const value: unknown = JSON.parse(readFileSync(path, "utf8"));
    if (!Array.isArray(value) || !value.every(isDestination))
      throw new Error(
        "Saved destinations could not be read. The original file has been preserved.",
      );
    return value;
  }

  saveAccounts(value: string[]) {
    this.write(join(this.directory, "destinations.json"), value);
  }
  save(draft: Draft) {
    this.write(this.path, draft);
  }

  saveTask(draft: Draft) {
    const id = draft.backgroundTask?.id;
    if (!id || !/^[a-f0-9-]{36}$/.test(id))
      throw new Error("Invalid background task.");
    const directory = join(this.directory, "tasks");
    mkdirSync(directory, { recursive: true, mode: 0o700 });
    chmodSync(directory, 0o700);
    this.write(join(directory, `${id}.json`), draft);
  }

  loadTask(id: string): Draft {
    if (!/^[a-f0-9-]{36}$/.test(id))
      throw new Error("Invalid background task.");
    const path = join(this.directory, "tasks", `${id}.json`);
    return existsSync(path)
      ? this.parse(readFileSync(path, "utf8"))
      : this.load();
  }

  saveTaskResult(id: string, draft: Draft) {
    if (!/^[a-f0-9-]{36}$/.test(id))
      throw new Error("Invalid background task.");
    this.write(join(this.directory, "tasks", `${id}.result.json`), draft);
  }

  private withTaskResult(draft: Draft): Draft {
    const id = draft.backgroundTask?.id;
    if (!id || !/^[a-f0-9-]{36}$/.test(id)) return draft;
    const path = join(this.directory, "tasks", `${id}.result.json`);
    return existsSync(path) ? this.parse(readFileSync(path, "utf8")) : draft;
  }

  finishTask(draft: Draft) {
    const id = draft.backgroundTask?.id;
    if (!id || !/^[a-f0-9-]{36}$/.test(id)) return;
    const path = join(this.directory, "tasks", `${id}.json`);
    if (existsSync(path)) unlinkSync(path);
  }

  openNewPost(legacy?: string) {
    const previous = this.load(legacy);
    if (hasContent(previous)) {
      if (previous.backgroundTask) this.saveTask(previous);
      this.archive(previous);
    }
    const fresh = newDraft(this.preferredAccounts());
    this.save(fresh);
    return fresh;
  }

  claimTask(id: string) {
    if (!/^[a-f0-9-]{36}$/.test(id))
      throw new Error("Invalid background task.");
    try {
      writeFileSync(join(this.directory, `task-${id}.lock`), "", {
        mode: 0o600,
        flag: "wx",
      });
      return true;
    } catch (error) {
      if ((error as NodeJS.ErrnoException).code === "EEXIST") return false;
      throw error;
    }
  }

  load(legacy?: string): Draft {
    const raw = existsSync(this.path)
      ? readFileSync(this.path, "utf8")
      : legacy;
    if (!raw) return newDraft(this.preferredAccounts());
    const draft = this.withTaskResult(this.parse(raw));
    if (!existsSync(this.path)) this.save(draft);
    return draft;
  }

  private parse(raw: string): Draft {
    try {
      // Drafts saved before a site could hold several accounts list their sites as platforms.
      const { platforms: sites, ...value } = JSON.parse(raw);
      const draft: Draft = {
        ...newDraft(this.preferredAccounts()),
        ...(sites === undefined ? {} : { accounts: sites }),
        ...value,
      };
      if (
        typeof draft.text !== "string" ||
        !/^[a-f0-9-]{36}$/.test(draft.requestId) ||
        !Array.isArray(draft.accounts) ||
        !draft.accounts.every(isDestination) ||
        !Array.isArray(draft.images) ||
        !draft.images.every(validAttachment) ||
        (draft.video !== undefined && !validAttachment(draft.video)) ||
        !Array.isArray(draft.previouslyPublished)
      )
        throw new Error("Invalid draft");
      if (draft.result) validateResult(draft, draft.result);
      return draft;
    } catch {
      throw new Error(
        "The saved draft could not be read. It has been preserved; recover native-draft.json in the extension support folder before composing.",
      );
    }
  }

  archive(draft: Draft) {
    if (!/^[a-f0-9-]{36}$/.test(draft.requestId))
      throw new Error("Invalid saved post.");
    const directory = join(this.directory, "saved-posts");
    mkdirSync(directory, { recursive: true, mode: 0o700 });
    chmodSync(directory, 0o700);
    this.write(join(directory, `${draft.requestId}.json`), draft);
  }

  savedPosts(): Draft[] {
    const directory = join(this.directory, "saved-posts");
    if (!existsSync(directory)) return [];
    return readdirSync(directory)
      .filter((name) => /^[a-f0-9-]{36}\.json$/.test(name))
      .map((name) => ({
        path: join(directory, name),
        modified: statSync(join(directory, name)).mtimeMs,
      }))
      .sort((a, b) => b.modified - a.modified)
      .map(({ path }) =>
        this.withTaskResult(this.parse(readFileSync(path, "utf8"))),
      );
  }

  removeAttachments(attachments: Attachment[]) {
    const retained = new Set(
      this.savedPosts().flatMap((draft) =>
        attachmentsOf(draft).map((item) => item.path),
      ),
    );
    const owned = [
      resolve(this.directory, "images"),
      resolve(this.directory, "videos"),
    ];
    for (const attachment of attachments) {
      if (retained.has(attachment.path)) continue;
      // Only delete copies owned by this extension, never a user's selected source file.
      if (!owned.includes(dirname(resolve(attachment.path)))) continue;
      try {
        unlinkSync(attachment.path);
      } catch {
        /* An unused private copy can be cleaned up later. */
      }
    }
  }
}
