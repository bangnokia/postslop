import {
  Action,
  ActionPanel,
  Detail,
  launchCommand,
  LaunchType,
  PopToRootType,
  environment,
  Form,
  getPreferenceValues,
  Icon,
  Keyboard,
  List,
  LocalStorage,
  showToast,
  showHUD,
  Toast,
  useNavigation,
} from "@raycast/api";
import { useEffect, useRef, useState } from "react";
import { join } from "node:path";
import { clientFor, Preferences, ServerStatus } from "./client";
import {
  Attachment,
  attachmentsOf,
  cleanPostURL,
  destinationName,
  destinationsOf,
  Draft,
  DraftStore,
  fullyPublished,
  hasContent,
  migrateDestinations,
  newDraft,
  onePerSite,
  platformNames,
  rememberPublished,
  resultDestination,
  retryFailed,
  siteOf,
  submissionAction,
} from "./draft";
import { importImage } from "./images";
import { importVideo, isVideoPath } from "./videos";
import { queueTask, taskIsActive } from "./background";

function message(error: unknown) {
  return error instanceof Error
    ? error.message
    : "Something went wrong. Your draft is kept.";
}

function SavedPosts({
  posts,
  onRestore,
}: {
  posts: Draft[];
  onRestore: (draft: Draft) => void;
}) {
  const { pop } = useNavigation();
  return (
    <List navigationTitle="Saved Posts">
      <List.EmptyView
        title="No Saved Posts"
        description="New Post keeps your previous draft or result here."
      />
      {posts.map((post) => (
        <List.Item
          key={post.requestId}
          title={
            post.text.trim().split("\n")[0] ||
            (post.video ? "Video post" : "Image post")
          }
          subtitle={
            post.result?.status || (post.submitted ? "Unconfirmed" : "Draft")
          }
          accessories={[
            { text: destinationsOf(post).map(destinationName).join(", ") },
          ]}
          actions={
            <ActionPanel>
              <Action
                title="Open Saved Post"
                icon={Icon.Document}
                onAction={() => {
                  onRestore(post);
                  pop();
                }}
              />
            </ActionPanel>
          }
        />
      ))}
    </List>
  );
}

export default function Postslop() {
  const { push } = useNavigation();
  const [client] = useState(() =>
    clientFor(getPreferenceValues<Preferences>()),
  );
  const store = useRef<DraftStore | undefined>(undefined);
  const current = useRef<Draft | undefined>(undefined);
  const busyRef = useRef(false);
  const [draft, setDraft] = useState<Draft>();
  const [server, setServer] = useState<ServerStatus>();
  const [loadingError, setLoadingError] = useState<string>();
  const [refreshing, setRefreshing] = useState(false);
  const [busy, setBusy] = useState<string>();
  const [notice, setNotice] = useState("Connecting to Postslop…");
  const [formVersion, setFormVersion] = useState(0);

  async function refreshAccounts() {
    setRefreshing(true);
    try {
      const status = await client.status();
      setServer(status);
      setNotice(
        status.publishingEnabled
          ? current.current?.submitted
            ? "Previous post kept. Check its result before retrying."
            : "Ready to publish. Drafts are saved automatically."
          : "Publishing is disabled in Postslop.",
      );
    } catch (error) {
      setServer(undefined);
      setNotice(message(error));
    } finally {
      setRefreshing(false);
    }
  }

  useEffect(() => {
    let active = true;
    void (async () => {
      try {
        const saved = new DraftStore(environment.supportPath);
        const legacy = await LocalStorage.getItem<string>("postslap-draft-v1");
        if (!active) return;
        const initial = saved.openNewPost(legacy);
        store.current = saved;
        current.current = initial;
        setDraft(initial);
        await refreshAccounts();
      } catch (error) {
        if (active) setLoadingError(message(error));
      }
    })();
    return () => {
      active = false;
    };
    // The client and extension support directory are fixed for this command's lifetime.
  }, []);

  useEffect(() => {
    if (!draft?.backgroundTask) return;
    const timer = setInterval(() => {
      try {
        const saved = store.current!.load();
        if (saved.result && fullyPublished(saved.result)) {
          store.current!.archive(saved);
          commit(newDraft(store.current!.preferredAccounts()));
          setNotice("Published. Ready for your next post.");
          setFormVersion((value) => value + 1);
          return;
        }
        current.current = saved;
        setDraft(saved);
        if (
          !saved.backgroundTask &&
          !saved.text &&
          !saved.images.length &&
          !saved.video
        ) {
          setNotice("Published. Ready for your next post.");
          setFormVersion((value) => value + 1);
        }
      } catch {
        setNotice(
          "Could not read the background result. Reopen Postslop to recover it.",
        );
      }
    }, 1000);
    return () => clearInterval(timer);
  }, [draft?.backgroundTask?.id]);

  function commit(next: Draft) {
    store.current!.save(next);
    current.current = next;
    setDraft(next);
  }

  function edit(
    patch: Partial<Pick<Draft, "text" | "accounts" | "images" | "video">>,
  ) {
    if (!current.current || current.current.submitted) return;
    const next = { ...current.current, ...patch };
    try {
      commit(next);
      if (patch.accounts) store.current!.saveAccounts(patch.accounts);
      setNotice("Draft saved on this Mac.");
    } catch {
      current.current = next;
      setDraft(next);
      setNotice(
        "Could not save the draft. Keep Raycast open and check disk permissions before publishing.",
      );
    }
  }

  // Only accounts that are set up, turned on and on a site Postslop publishes to are offered; until Postslop
  // answers, the draft's own.
  const offered = server
    ? server.accounts
        .filter(
          (account) =>
            account.connected &&
            account.enabled &&
            account.publishing !== false,
        )
        .map((account) => account.id)
    : (draft?.accounts ?? []);
  // Groups with an account to offer, and the one the chosen accounts make up.
  const groups = (server?.groups ?? [])
    .map((group) => ({
      name: group.name,
      accounts: group.accounts.filter((id) => offered.includes(id)),
    }))
    .filter((group) => group.accounts.length);
  const chosenGroup =
    groups.find(
      (group) =>
        group.accounts.length === draft?.accounts.length &&
        group.accounts.every((id) => draft.accounts.includes(id)),
    )?.name ?? "";
  // A draft from before a site could hold several accounts names sites: each becomes the site's only account.
  useEffect(() => {
    const value = current.current;
    if (!server || !value || value.submitted) return;
    const kept = migrateDestinations(
      value.accounts,
      server.accounts.map((account) => account.id),
    ).filter((id) => offered.includes(id));
    if (
      kept.length !== value.accounts.length ||
      kept.some((id, index) => id !== value.accounts[index])
    )
      commit({ ...value, accounts: kept });
  }, [server, draft?.requestId]);

  function site(destination: string) {
    return server?.platforms.find((item) => item.id === siteOf(destination));
  }

  function imageLimit(value: Draft) {
    return Math.min(
      4,
      ...value.accounts.map(
        (id) => site(id)?.maxImages ?? (siteOf(id) === "dev-null" ? 3 : 4),
      ),
    );
  }

  function chooseAccounts(chosen: string[]) {
    const accounts = onePerSite(chosen, current.current?.accounts ?? []);
    edit({ accounts });
    const replaced = chosen.filter((id) => !accounts.includes(id));
    if (replaced.length)
      setNotice(
        `A post goes to each site once, so ${replaced.map(destinationName).join(", ")} was replaced.`,
      );
  }

  function chooseGroup(name: string) {
    const accounts = groups.find((group) => group.name === name)?.accounts;
    if (!accounts || name === chosenGroup) return;
    edit({ accounts });
  }

  async function changeImages(paths: (string | undefined)[]) {
    const previous = current.current;
    if (!previous || previous.submitted || busyRef.current) return;
    if (paths.length > imageLimit(previous)) {
      await showToast({
        style: Toast.Style.Failure,
        title: `Selected destinations allow ${imageLimit(previous)} images`,
      });
      return;
    }
    busyRef.current = true;
    setBusy("Preparing images…");
    const imported: Attachment[] = [];
    try {
      const retained = previous.images.filter((image) =>
        paths.includes(image.path),
      );
      for (const path of paths) {
        if (path && previous.images.some((image) => image.path === path))
          continue;
        imported.push(
          await importImage(
            join(environment.assetsPath, "image-helper"),
            environment.supportPath,
            path,
          ),
        );
      }
      commit({ ...current.current!, images: [...retained, ...imported] });
      store.current!.removeAttachments(
        previous.images.filter((image) => !paths.includes(image.path)),
      );
      setNotice("Images attached and saved on this Mac.");
    } catch (error) {
      store.current!.removeAttachments(
        imported.filter(
          (image) =>
            !current.current?.images.some((item) => item.path === image.path),
        ),
      );
      setNotice(message(error));
      await showToast({
        style: Toast.Style.Failure,
        title: "Could Not Attach Image",
        message: message(error),
      });
    } finally {
      busyRef.current = false;
      setBusy(undefined);
    }
  }

  // The picker's paths: images, or one video on its own.
  async function changeAttachments(paths: (string | undefined)[]) {
    const previous = current.current;
    if (!previous || previous.submitted || busyRef.current) return;
    const videos = paths.filter((path): path is string =>
      Boolean(path && isVideoPath(path)),
    );
    const imagePaths = paths.filter((path) => !path || !isVideoPath(path));
    if (videos.length > 1 || (videos.length === 1 && imagePaths.length)) {
      await showToast({
        style: Toast.Style.Failure,
        title: "Images or One Video",
        message: "A post takes up to four images or one video, not both.",
      });
      return;
    }
    if (!videos.length) {
      if (previous.video) {
        commit({ ...previous, video: undefined });
        store.current!.removeAttachments([previous.video]);
      }
      return changeImages(imagePaths);
    }
    if (videos[0] === previous.video?.path) return;
    busyRef.current = true;
    setBusy("Preparing video…");
    let imported: Attachment | undefined;
    try {
      imported = await importVideo(
        environment.supportPath,
        videos[0],
        server?.limits?.maxVideoBytes,
      );
      commit({ ...current.current!, images: [], video: imported });
      store.current!.removeAttachments(attachmentsOf(previous));
      setNotice("Video attached and saved on this Mac.");
    } catch (error) {
      if (imported && current.current?.video?.path !== imported.path)
        store.current!.removeAttachments([imported]);
      setNotice(message(error));
      await showToast({
        style: Toast.Style.Failure,
        title: "Could Not Attach Video",
        message: message(error),
      });
    } finally {
      busyRef.current = false;
      setBusy(undefined);
    }
  }

  async function publish(forceCheck = false) {
    let submitted = current.current;
    if (!submitted) return;
    if (taskIsActive(submitted)) {
      await showHUD("Posting…", { popToRootType: PopToRootType.Immediate });
      return;
    }
    if (busyRef.current) return;
    busyRef.current = true;
    const checking =
      forceCheck || submissionAction(submitted) === "Check Result";
    let queued: Draft | undefined;
    try {
      if (!checking) {
        if (submissionAction(submitted) === "Retry Failed")
          submitted = retryFailed(submitted);
        if (
          !submitted.text.trim() &&
          !submitted.images.length &&
          !submitted.video
        )
          throw new Error(
            "Write something or attach an image or a video first.",
          );
        if (!submitted.accounts.length)
          throw new Error("Choose at least one account.");
        if (
          new Set(submitted.accounts.map(siteOf)).size !==
          submitted.accounts.length
        )
          throw new Error(
            "Choose one account per site: a post goes to each site once.",
          );
        if (submitted.images.length > imageLimit(submitted))
          throw new Error(
            `Selected destinations allow ${imageLimit(submitted)} images.`,
          );
        if (submitted.video) {
          const refusing = submitted.accounts.filter(
            (id) => site(id)?.maxVideoSeconds === null,
          );
          if (refusing.length)
            throw new Error(
              `${refusing.map((id) => platformNames[siteOf(id)]).join(", ")} ${refusing.length === 1 ? "takes" : "take"} no videos yet. Remove ${refusing.length === 1 ? "it" : "them"} or the video.`,
            );
        }
        if (
          Array.from(submitted.text).length > 3000 ||
          attachmentsOf(submitted).some(
            (item) => Array.from(item.alt).length > 1000,
          )
        )
          throw new Error(
            "Use up to 3,000 characters of text and 1,000 characters of image or video description.",
          );
      }
      queued = queueTask(
        store.current!,
        submitted,
        checking ? "check" : "publish",
      );
      current.current = queued;
      setDraft(queued);
      await launchCommand({
        name: "publish-background",
        type: LaunchType.UserInitiated,
        context: { taskId: queued.backgroundTask!.id },
      });
    } catch (error) {
      if (
        queued &&
        store.current!.load().backgroundTask?.id === queued.backgroundTask?.id
      ) {
        // A launch failure must keep the same request ID for safe recovery.
        commit({
          ...queued,
          backgroundTask: undefined,
          uncertainty:
            "Background launch was not confirmed. Use Check Result or Retry Safely.",
        });
      }
      setNotice(message(error));
      const toast = await showToast({
        style: Toast.Style.Failure,
        title: "Could Not Queue Post",
        message: message(error),
      });
      setTimeout(() => void toast.hide(), 2000);
    } finally {
      busyRef.current = false;
    }
  }

  function clearDraft() {
    if (busyRef.current || !current.current) return;
    const previous = current.current;
    try {
      commit(newDraft(store.current!.preferredAccounts()));
      store.current!.removeAttachments(attachmentsOf(previous));
      setFormVersion((value) => value + 1);
      setNotice("Ready for your next post.");
    } catch {
      setNotice("Could not clear the saved draft. Check disk permissions.");
    }
  }

  function startNewPost() {
    const previous = current.current;
    if (!previous || busyRef.current || taskIsActive(previous)) return;
    try {
      if (hasContent(previous)) store.current!.archive(previous);
      commit(newDraft(store.current!.preferredAccounts()));
      setFormVersion((value) => value + 1);
      setNotice("Ready for a new post. Your previous post is in Saved Posts.");
    } catch (error) {
      setNotice(message(error));
    }
  }

  function showSavedPosts() {
    if (busyRef.current || !current.current || taskIsActive(current.current))
      return;
    try {
      push(
        <SavedPosts
          posts={store.current!.savedPosts()}
          onRestore={(saved) => {
            const previous = current.current!;
            if (hasContent(previous)) store.current!.archive(previous);
            commit(saved);
            setFormVersion((value) => value + 1);
            setNotice("Saved post restored.");
          }}
        />,
      );
    } catch (error) {
      setNotice(message(error));
    }
  }

  function editAsNewPost() {
    if (!current.current?.result || busyRef.current) return;
    const previous = current.current;
    try {
      commit({
        ...newDraft(previous.accounts),
        text: previous.text,
        images: previous.images,
        video: previous.video,
        previouslyPublished: rememberPublished(previous),
      });
      setFormVersion((value) => value + 1);
      setNotice(
        "Editing a new post. Publishing sends it again to the selected accounts.",
      );
    } catch {
      setNotice("Could not save the draft. Check disk permissions.");
    }
  }

  if (loadingError)
    return <Detail navigationTitle="Postslop" markdown={loadingError} />;
  if (!draft)
    return (
      <Detail
        navigationTitle="Postslop"
        isLoading
        markdown={
          busy ? `${busy}\n\nYour draft is saved.` : "Loading your saved draft…"
        }
      />
    );
  const inBackground = taskIsActive(draft);
  const action = inBackground ? "Posting…" : submissionAction(draft);
  const locked = draft.submitted;
  const canEditResult = Boolean(
    !inBackground &&
    draft.result &&
    !draft.result.results.some((item) => item.status === "unknown"),
  );
  const warning =
    !locked && draft.previouslyPublished.length
      ? `A previous version was published to ${draft.previouslyPublished.map(destinationName).join(", ")}. This is a new post.`
      : undefined;
  return (
    <Form
      key={formVersion}
      navigationTitle="Postslop"
      isLoading={refreshing || Boolean(busy)}
      actions={
        <ActionPanel>
          <Action.SubmitForm
            title={action}
            icon={
              action === "Check Result" ? Icon.ArrowClockwise : Icon.ArrowUp
            }
            shortcut={{ modifiers: ["cmd"], key: "return" }}
            onSubmit={() => publish()}
          />
          {!locked && (
            <Action
              title="Paste Image"
              icon={Icon.Clipboard}
              shortcut={{ modifiers: ["ctrl", "shift"], key: "v" }}
              onAction={() =>
                changeAttachments([
                  ...attachmentsOf(draft).map((item) => item.path),
                  undefined,
                ])
              }
            />
          )}
          {!inBackground && (
            <Action
              title="New Post"
              icon={Icon.Plus}
              shortcut={Keyboard.Shortcut.Common.New}
              onAction={startNewPost}
            />
          )}
          {!inBackground && (
            <Action
              title="Saved Posts"
              icon={Icon.Clock}
              onAction={showSavedPosts}
            />
          )}
          {locked && !inBackground && action !== "Check Result" && (
            <Action
              title="Check Result"
              icon={Icon.ArrowClockwise}
              onAction={() => publish(true)}
            />
          )}
          {canEditResult && (
            <Action
              title="Edit as New Post"
              icon={Icon.Pencil}
              onAction={editAsNewPost}
            />
          )}
          <Action
            title="Refresh Accounts"
            icon={Icon.ArrowClockwise}
            shortcut={Keyboard.Shortcut.Common.Refresh}
            onAction={refreshAccounts}
          />
          {draft.result?.results.map((item) => {
            const url = cleanPostURL(item.url);
            return url ? (
              <Action.OpenInBrowser
                key={item.platform}
                title={`View ${destinationName(resultDestination(draft, item))} Post`}
                url={url}
              />
            ) : null;
          })}
          {(!locked || canEditResult) && (
            <Action
              title="Clear Draft"
              icon={Icon.Trash}
              style={Action.Style.Destructive}
              onAction={clearDraft}
            />
          )}
        </ActionPanel>
      }
    >
      {locked ? (
        <Form.Description
          title="Post"
          text={draft.text || (draft.video ? "Video only" : "Images only")}
        />
      ) : (
        <Form.TextArea
          id="text"
          title="Post"
          placeholder="What’s on your mind?"
          value={draft.text}
          onChange={(text) => edit({ text })}
          autoFocus
        />
      )}
      {!locked && (
        <Form.FilePicker
          id="attachments"
          title="Attachments"
          value={attachmentsOf(draft).map((item) => item.path)}
          canChooseDirectories={false}
          allowMultipleSelection
          onChange={changeAttachments}
          info="Choose up to four images or one MP4 or MOV video (up to 20 MiB), or paste an image with ⌃⇧V. Remove an attachment using its × button."
        />
      )}
      <Form.Description
        text={
          busy ||
          `${Array.from(draft.text).length} characters · ${draft.video ? `1 video (${(draft.video.bytes / 1024 / 1024).toFixed(1)} MiB)` : `${draft.images.length}/${imageLimit(draft)} images`}`
        }
      />
      {!locked && groups.length > 0 && (
        <Form.Dropdown
          id="group"
          title="Group"
          value={chosenGroup}
          onChange={chooseGroup}
          info="Choose a group's accounts, then add or remove accounts below."
        >
          <Form.Dropdown.Item value="" title="None" />
          {groups.map((group) => (
            <Form.Dropdown.Item
              key={group.name}
              value={group.name}
              title={group.name}
            />
          ))}
        </Form.Dropdown>
      )}
      {locked ? (
        <Form.Description
          title="Accounts"
          text={destinationsOf(draft).map(destinationName).join(", ")}
        />
      ) : (
        <Form.TagPicker
          id="accounts"
          title="Accounts"
          value={draft.accounts}
          onChange={chooseAccounts}
          info="One account per site: choosing another account on a site replaces the first."
        >
          {offered.map((id) => (
            <Form.TagPicker.Item
              key={id}
              value={id}
              title={
                draft.video && site(id)?.maxVideoSeconds === null
                  ? `${destinationName(id)} (no videos)`
                  : destinationName(id)
              }
            />
          ))}
        </Form.TagPicker>
      )}
      {!locked &&
        draft.images.map((image, index) => (
          <Form.TextField
            key={image.path}
            id={`alt-${index}`}
            title={`Image ${index + 1} Description`}
            placeholder="Optional alt text"
            value={image.alt}
            onChange={(alt) =>
              edit({
                images: draft.images.map((item) =>
                  item.path === image.path ? { ...item, alt } : item,
                ),
              })
            }
          />
        ))}
      {!locked && draft.video && (
        <Form.TextField
          id="video-alt"
          title="Video Description"
          placeholder="Optional alt text"
          value={draft.video.alt}
          onChange={(alt) => edit({ video: { ...draft.video!, alt } })}
        />
      )}
      <Form.Separator />
      <Form.Description
        title="Status"
        text={
          inBackground
            ? "Publishing in the background. You can close Raycast; a brief notification will show the result."
            : draft.uncertainty || notice
        }
      />
      {warning && <Form.Description title="New Post" text={warning} />}
      {draft.result?.results.map((item) => (
        <Form.Description
          key={item.platform}
          title={destinationName(resultDestination(draft, item))}
          text={
            item.status === "published"
              ? "Published ✓"
              : item.error || item.status
          }
        />
      ))}
      {locked && (
        <Form.Description
          text={
            action === "Check Result"
              ? "Check Result recovers the previous attempt without sending it again."
              : "Retry Safely reuses the same request ID. Retry Failed sends only to accounts that definitely failed."
          }
        />
      )}
      <Form.Separator />
      {server ? (
        [
          ...server.accounts.map((account) => (
            <Form.Description
              key={account.id}
              title={account.label}
              text={`@${account.handle || account.id.slice(account.platform.length + 1)} · ${account.available ? "Ready" : account.reason || "Unavailable"}`}
            />
          )),
          // A site without accounts says how to add one.
          ...server.platforms
            .filter((item) => !item.accounts?.length)
            .map((item) => (
              <Form.Description
                key={item.id}
                title={item.label}
                text={`No account · ${item.reason || "Not connected"}`}
              />
            )),
        ]
      ) : (
        <Form.Description text="Checking accounts…" />
      )}
      {!locked && (
        <Form.Description text="⌘↵ publish in background · ⌃⇧V paste image · ⌘V paste text." />
      )}
    </Form>
  );
}
