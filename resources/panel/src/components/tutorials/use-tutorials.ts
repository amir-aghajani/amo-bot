import { queryOptions, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type { TutorialGuide, TutorialGuidePatchRequest, TutorialMedia, TutorialPlatform, TutorialsResponse } from '@/lib/api-types'
import { putSaved } from '@/lib/query-client'
import { queryKeys } from '@/lib/query-keys'

/*
 * «آموزش‌ها»' one read — the shop's devices, each with its guides and their media, its limits and its files' space — and
 * the writes its screens make on the cached tree, as useRows does for a flat list: a switch flipped at once (put back if
 * refused), a row moved up or down, a row deleted, a piece saved by its form put in its place. The writes go one after
 * another (one mutation scope), so the server ends where the screen does; a failed one reads the tree again. A move's
 * answer gives its order alone: a change made while it was on its way (a switch queued behind it, a caption saved) stays.
 * An answer of one piece carries no `usage`: what changes the files' space (a file added, anything deleted) reads the
 * tree again.
 */

const tutorialsQuery = queryOptions({ queryKey: queryKeys.tutorials, queryFn: () => api.get<TutorialsResponse>('/tutorials') })

type Tree = TutorialsResponse

/** The ids with the one at `index` swapped with its neighbour `delta` away; null at an end. */
export function swapped(ids: number[], index: number, delta: -1 | 1): number[] | null {
  const from = ids[index]
  const to = ids[index + delta]
  if (from === undefined || to === undefined) return null
  const next = [...ids]
  next[index] = to
  next[index + delta] = from
  return next
}

/** The ids of rows, in their order. */
const idsOf = (rows: { id: number }[]) => rows.map((row) => row.id)

/** Rows in the order the ids give; a row they do not name (added meanwhile) stays, at the end. */
function ordered<R extends { id: number }>(rows: R[], ids: number[]): R[] {
  const byId = new Map(rows.map((row) => [row.id, row]))
  return [...ids.flatMap((id) => byId.get(id) ?? []), ...rows.filter((row) => !ids.includes(row.id))]
}

/** The tree with a platform in its place, or after the others when it is new. */
function withPlatform(tree: Tree, platform: TutorialPlatform): Tree {
  const known = tree.platforms.some((row) => row.id === platform.id)
  return { ...tree, platforms: known ? tree.platforms.map((row) => (row.id === platform.id ? platform : row)) : [...tree.platforms, platform] }
}

/** The tree with a platform switched on or off, the rest of it as it is now. */
function switchPlatform(tree: Tree, id: number, is_active: boolean): Tree {
  return { ...tree, platforms: tree.platforms.map((row) => (row.id === id ? { ...row, is_active } : row)) }
}

/**
 * The tree with a guide in its place — moved to the end of its platform's guides when it changed platform, after them
 * when it is new.
 */
function withGuide(tree: Tree, guide: TutorialGuide): Tree {
  return {
    ...tree,
    platforms: tree.platforms.map((platform) => {
      const here = platform.guides.some((row) => row.id === guide.id)
      if (platform.id !== guide.platform_id) return here ? { ...platform, guides: platform.guides.filter((row) => row.id !== guide.id) } : platform
      return { ...platform, guides: here ? platform.guides.map((row) => (row.id === guide.id ? guide : row)) : [...platform.guides, guide] }
    }),
  }
}

/** The tree with the guide that has `id` changed by `change`. */
function mapGuide(tree: Tree, id: number, change: (guide: TutorialGuide) => TutorialGuide): Tree {
  return { ...tree, platforms: tree.platforms.map((platform) => ({ ...platform, guides: platform.guides.map((guide) => (guide.id === id ? change(guide) : guide)) })) }
}

/** The tree with a media item in its place in its guide, or after the guide's others when it is new. */
function withMedia(tree: Tree, guideId: number, media: TutorialMedia): Tree {
  return mapGuide(tree, guideId, (guide) => ({
    ...guide,
    media: guide.media.some((row) => row.id === media.id) ? guide.media.map((row) => (row.id === media.id ? media : row)) : [...guide.media, media],
  }))
}

/**
 * Media with the item that has `oldId` swapped for `media` in its place; added after them when it is gone meanwhile. A
 * read that already brought the new item leaves them as they are: it holds the server's order.
 */
function replaced(rows: TutorialMedia[], oldId: number, media: TutorialMedia): TutorialMedia[] {
  if (rows.some((row) => row.id === media.id)) return rows
  return rows.some((row) => row.id === oldId) ? rows.map((row) => (row.id === oldId ? media : row)) : [...rows, media]
}

/** A platform of the tree by its id. */
export function platformOf(tree: Tree | undefined, id: number): TutorialPlatform | undefined {
  return tree?.platforms.find((platform) => platform.id === id)
}

/** A guide of the tree by its id, wherever it is. */
export function guideOf(tree: Tree | undefined, id: number): TutorialGuide | undefined {
  return tree?.platforms.flatMap((platform) => platform.guides).find((guide) => guide.id === id)
}

/** The read and the writes of «آموزش‌ها». */
export function useTutorials() {
  const queryClient = useQueryClient()
  const read = useQuery(tutorialsQuery)
  const { queryKey } = tutorialsQuery
  const scope = { id: 'tutorials' }

  /** Change the cached tree from what it is now, not from what this render saw. */
  const write = (change: (tree: Tree) => Tree) => queryClient.setQueryData<Tree>(queryKey, (current) => (current ? change(current) : current))
  const refetch = () => void queryClient.invalidateQueries({ queryKey })
  // A read in flight would land over the change about to be shown.
  const settle = () => queryClient.cancelQueries({ queryKey })
  /** A piece its form saved, put in the tree. */
  const put = (change: (tree: Tree) => Tree) => putSaved<Tree>(queryClient, queryKey, (current) => current && change(current))

  const patchPlatform = useMutation({
    scope,
    mutationFn: ({ platform, is_active }: { platform: TutorialPlatform; is_active: boolean }) => api.patch(`/tutorials/platforms/${platform.id}`, { is_active }),
    onMutate: async ({ platform, is_active }) => {
      await settle()
      write((tree) => switchPlatform(tree, platform.id, is_active))
    },
    onSuccess: (answer) => write((tree) => withPlatform(tree, answer.platform)),
    onError: (_error, { platform }) => {
      write((tree) => switchPlatform(tree, platform.id, platform.is_active))
      refetch()
    },
  })

  const reorderPlatforms = useMutation({
    scope,
    mutationFn: (ids: number[]) => api.post('/tutorials/platforms/reorder', { ids }),
    onMutate: async (ids) => {
      await settle()
      write((tree) => ({ ...tree, platforms: ordered(tree.platforms, ids) }))
    },
    // Its order alone: the rest of the answer was read before a change queued behind it (a switch) is.
    onSuccess: (answer) => write((tree) => ({ ...tree, platforms: ordered(tree.platforms, idsOf(answer.platforms)) })),
    onError: refetch,
  })

  // Quiet: a refused delete is said by the dialog that asked (RemoveConfirm), which stays open.
  const removePlatform = useMutation({
    scope,
    mutationFn: (platform: TutorialPlatform) => api.delete(`/tutorials/platforms/${platform.id}`),
    meta: { quiet: true },
    onSuccess: (_, platform) => {
      write((tree) => ({ ...tree, platforms: tree.platforms.filter((row) => row.id !== platform.id) }))
      refetch()
    },
  })

  const patchGuide = useMutation({
    scope,
    mutationFn: ({ guide, changes }: { guide: TutorialGuide; changes: TutorialGuidePatchRequest }) => api.patch(`/tutorials/guides/${guide.id}`, changes),
    onMutate: async ({ guide, changes }) => {
      await settle()
      write((tree) => mapGuide(tree, guide.id, (row) => ({ ...row, ...changes })))
    },
    onSuccess: (answer) => write((tree) => withGuide(tree, answer.guide)),
    onError: (_error, { guide }) => {
      write((tree) => mapGuide(tree, guide.id, (row) => ({ ...row, is_active: guide.is_active, featured: guide.featured })))
      refetch()
    },
  })

  const reorderGuides = useMutation({
    scope,
    mutationFn: ({ platform, ids }: { platform: TutorialPlatform; ids: number[] }) => api.post(`/tutorials/platforms/${platform.id}/guides/reorder`, { ids }),
    onMutate: async ({ platform, ids }) => {
      await settle()
      write((tree) => ({ ...tree, platforms: tree.platforms.map((row) => (row.id === platform.id ? { ...row, guides: ordered(row.guides, ids) } : row)) }))
    },
    onSuccess: (answer) =>
      write((tree) => ({ ...tree, platforms: tree.platforms.map((row) => (row.id === answer.platform.id ? { ...row, guides: ordered(row.guides, idsOf(answer.platform.guides)) } : row)) })),
    onError: refetch,
  })

  const removeGuide = useMutation({
    scope,
    mutationFn: (guide: TutorialGuide) => api.delete(`/tutorials/guides/${guide.id}`),
    meta: { quiet: true },
    onSuccess: (_, guide) => {
      write((tree) => ({ ...tree, platforms: tree.platforms.map((platform) => ({ ...platform, guides: platform.guides.filter((row) => row.id !== guide.id) })) }))
      refetch()
    },
  })

  const reorderMedia = useMutation({
    scope,
    mutationFn: ({ guide, ids }: { guide: TutorialGuide; ids: number[] }) => api.post(`/tutorials/guides/${guide.id}/media/reorder`, { ids }),
    onMutate: async ({ guide, ids }) => {
      await settle()
      write((tree) => mapGuide(tree, guide.id, (row) => ({ ...row, media: ordered(row.media, ids) })))
    },
    onSuccess: (answer) => write((tree) => mapGuide(tree, answer.guide.id, (row) => ({ ...row, media: ordered(row.media, idsOf(answer.guide.media)) }))),
    onError: refetch,
  })

  const removeMedia = useMutation({
    scope,
    mutationFn: ({ media }: { guide: TutorialGuide; media: TutorialMedia }) => api.delete(`/tutorials/media/${media.id}`),
    meta: { quiet: true },
    onSuccess: (_, { guide, media }) => {
      write((tree) => mapGuide(tree, guide.id, (row) => ({ ...row, media: row.media.filter((item) => item.id !== media.id) })))
      refetch()
    },
  })

  // Quiet: the dialog that asked says why a copy was refused, and stays open.
  const copyGuide = useMutation({
    scope,
    mutationFn: ({ guide, platform_id, title }: { guide: TutorialGuide; platform_id: number; title?: string }) =>
      api.post(`/tutorials/guides/${guide.id}/copy`, title === undefined ? { platform_id } : { platform_id, title }),
    meta: { quiet: true },
    // Its files take space: the tree is read again for it.
    onSuccess: (answer) => {
      write((tree) => withGuide(tree, answer.guide))
      refetch()
    },
  })

  // Quiet: the question that asked says why it was refused. A run stopped part way (the disk full) keeps what it added,
  // so the tree is read again either way.
  const copyMain = useMutation({
    scope,
    mutationFn: () => api.post('/tutorials/copy-main'),
    meta: { quiet: true },
    onSettled: refetch,
  })

  return {
    read,
    tree: read.data,
    refetch,
    /** A platform its form saved. */
    putPlatform: (platform: TutorialPlatform) => put((tree) => withPlatform(tree, platform)),
    /** A guide its form saved — moved, when it went to another platform. */
    putGuide: (guide: TutorialGuide) => put((tree) => withGuide(tree, guide)),
    /** A media item added or changed: a file added takes space, so the tree is read again for it. */
    putMedia: (guide: TutorialGuide, media: TutorialMedia, { added = false } = {}) => {
      const change = (tree: Tree) => withMedia(tree, guide.id, media)
      if (!added) {
        put(change)
        return
      }
      write(change)
      refetch()
    },
    /** A file replaced: the new item in the old one's place (another id), then the tree read again for the space. */
    putReplaced: (guide: TutorialGuide, oldId: number, media: TutorialMedia) => {
      write((tree) => mapGuide(tree, guide.id, (row) => ({ ...row, media: replaced(row.media, oldId, media) })))
      refetch()
    },
    patchPlatform,
    reorderPlatforms,
    removePlatform,
    patchGuide,
    reorderGuides,
    removeGuide,
    reorderMedia,
    removeMedia,
    copyGuide,
    copyMain,
  }
}

export type Tutorials = ReturnType<typeof useTutorials>
