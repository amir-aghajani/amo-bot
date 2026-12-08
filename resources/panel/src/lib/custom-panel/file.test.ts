import fs from 'node:fs'
import path from 'node:path'
import { describe, expect, it } from 'vitest'
import { readRecipeFile, recipeFile, recipeFileName } from '@/lib/custom-panel/file'
import { newRecipe } from '@/lib/custom-panel/recipe'

describe('a recipe’s file', () => {
  it('is named after the server where its name allows', () => {
    expect(recipeFileName('Germany 1')).toBe('custom-panel-germany-1.json')
    expect(recipeFileName('آلمان')).toBe('custom-panel.json')
  })

  it('reads back as the recipe it was written from', () => {
    const recipe = newRecipe()
    const read = readRecipeFile(recipeFile(recipe))
    expect(read).toEqual({ recipe })
  })

  it('holds the sign-in of the mode chosen alone', () => {
    const recipe = newRecipe()
    recipe.auth.mode = 'none'
    expect(JSON.parse(recipeFile(recipe)).auth).toEqual({ mode: 'none' })
  })

  it('reads a file with a byte order mark', () => {
    expect('recipe' in readRecipeFile(`﻿${recipeFile(newRecipe())}`)).toBe(true)
  })

  it('refuses what is no JSON, no recipe, or a version it does not read', () => {
    expect(readRecipeFile('nope')).toEqual({ problem: expect.any(String) })
    expect(readRecipeFile('[1, 2]')).toEqual({ problem: expect.any(String) })
    expect(readRecipeFile('{"a": 1}')).toEqual({ problem: expect.any(String) })
    expect(readRecipeFile('{"version": 2, "requests": {}}')).toEqual({ problem: expect.stringContaining('نسخه') })
  })
})

describe('a recipe file of the server’s own', () => {
  it.each(['custom-panel-0.12-rig.json', 'custom-panel-connectix.json'])('%s saves again as it was', (name) => {
    const text = fs.readFileSync(path.join(import.meta.dirname, '../../../../../tests/Fixtures', name), 'utf8')
    const read = readRecipeFile(text)
    if (!('recipe' in read)) throw new Error(read.problem)
    expect(recipeFile(read.recipe)).toBe(`${JSON.stringify(JSON.parse(text), null, 2)}\n`)
  })
})
