import { readRecipe, recipeToSend, type Recipe } from '@/lib/custom-panel/recipe'

/*
 * A recipe as a file to keep or share: the recipe alone, as it is sent — never a secret, which lives in the server
 * form's own fields (the token, the password) and only stands in the recipe as `{{token}}` and `{{password}}`.
 */

/** The file's name, from the server's name where it has one: «custom-panel-germany-1.json». */
export function recipeFileName(serverName: string): string {
  const slug = serverName
    .trim()
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
  return slug === '' ? 'custom-panel.json' : `custom-panel-${slug}.json`
}

/** The file's text: the recipe as sent, two spaces deep. */
export function recipeFile(recipe: Recipe): string {
  return `${JSON.stringify(recipeToSend(recipe), null, 2)}\n`
}

/** A file read: the recipe in it, or why it holds none. */
export type FileReading = { recipe: Recipe } | { problem: string }

/**
 * The recipe a file holds, its parts read as the server keeps them (readRecipe). Refused: a file that is no JSON, a JSON
 * that is no recipe (no `version` and `requests`), and a recipe of a version this shop does not read.
 */
export function readRecipeFile(text: string): FileReading {
  let data: unknown
  try {
    data = JSON.parse(text.replace(/^\uFEFF/, ''))
  } catch {
    return { problem: 'این فایل JSON نیست.' }
  }
  if (typeof data !== 'object' || data === null || Array.isArray(data) || !('requests' in data) || !('version' in data)) {
    return { problem: 'این فایل دستورهای پنل سفارشی نیست.' }
  }
  if (data.version !== 1) return { problem: 'نسخه این فایل دستورها را این فروشگاه نمی‌شناسد.' }
  return { recipe: readRecipe(data) }
}
