import {
  cleanup,
  fireEvent,
  render,
  screen,
  waitFor,
} from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import EditCoursePage from './EditCoursePage.jsx'
import { apiRequest } from '../services/api.js'
import { prepareCsrf } from '../services/auth.js'
import { getSpecialtyCoaches } from '../services/specialities.js'

vi.mock('../services/api.js', () => ({ apiRequest: vi.fn() }))
vi.mock('../services/auth.js', () => ({ prepareCsrf: vi.fn() }))
vi.mock('../services/specialities.js', () => ({ getSpecialtyCoaches: vi.fn() }))

const owner = { id: 2, name: 'Responsable' }
const first = { id: 3, name: 'Coach actual' }
const second = { id: 4, name: 'Otro Coach' }
const course = {
  id: 7,
  title: 'Curso de prueba',
  specialty_id: 1,
  coach_id: 2,
  coach: owner,
  level: 'beginner',
  additional_coaches: [first],
  cover_url: null,
  banner_url: null,
  can_change_responsible: false,
}

function page(data, lastPage = 1) {
  return { data, meta: { last_page: lastPage } }
}

async function openEditor() {
  render(
    <MemoryRouter initialEntries={['/courses/7/edit']}>
      <Routes>
        <Route path="/courses/:courseId/edit" element={<EditCoursePage />} />
      </Routes>
    </MemoryRouter>,
  )
  const select = await screen.findByLabelText('Coaches colaboradores')
  return select
}

function choose(select, ids) {
  for (const option of select.options)
    option.selected = ids.includes(Number(option.value))
  fireEvent.change(select)
}

function selected(select) {
  return [...select.selectedOptions].map((option) => Number(option.value))
}

beforeEach(() => {
  vi.resetAllMocks()
  prepareCsrf.mockResolvedValue(undefined)
  apiRequest.mockResolvedValue({ data: course })
  getSpecialtyCoaches.mockResolvedValue(page([owner, first, second]))
})
afterEach(cleanup)

it('loads all candidate pages, excludes the responsible Coach and retains unavailable assignments until removed', async () => {
  const unavailable = { id: 99, name: 'Coach anterior' }
  apiRequest.mockResolvedValue({
    data: { ...course, additional_coaches: [first, unavailable] },
  })
  getSpecialtyCoaches
    .mockResolvedValueOnce(page([owner, first], 2))
    .mockResolvedValueOnce(page([second], 2))
  const select = await openEditor()
  await waitFor(() => expect(select.disabled).toBe(false))

  expect(getSpecialtyCoaches).toHaveBeenNthCalledWith(1, 1, 1)
  expect(getSpecialtyCoaches).toHaveBeenNthCalledWith(2, 1, 2)
  expect([...select.options].some((option) => option.value === '2')).toBe(false)
  expect(selected(select)).toEqual([3, 99])
  const oldOption = screen.getByRole('option', {
    name: 'Coach anterior (revisar asignación)',
  })
  expect(oldOption.disabled).toBe(false)
  choose(select, [3])
  expect(oldOption.disabled).toBe(true)
  expect(apiRequest).toHaveBeenCalledTimes(1)
})

it('omits unchanged collaborators and refreshes their baseline after saving a new selection', async () => {
  const changedLevel = { ...course, level: 'advanced' }
  const changedTeam = { ...changedLevel, additional_coaches: [second] }
  apiRequest
    .mockResolvedValueOnce({ data: course })
    .mockResolvedValueOnce({ data: changedLevel })
    .mockResolvedValueOnce({ data: changedTeam })
    .mockResolvedValue({ data: changedTeam })
  const select = await openEditor()
  await waitFor(() => expect(select.disabled).toBe(false))
  fireEvent.change(screen.getByLabelText('Nivel del curso'), {
    target: { value: 'advanced' },
  })
  fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
  await screen.findByText('Curso actualizado.')
  expect(apiRequest.mock.calls[1][1].body).toEqual({ level: 'advanced' })

  choose(select, [4])
  fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
  await waitFor(() => expect(apiRequest).toHaveBeenCalledTimes(3))
  await screen.findByText('Curso actualizado.')
  expect(apiRequest.mock.calls[2][1].body).toEqual({
    level: 'advanced',
    additional_coach_ids: [4],
  })
  expect(selected(select)).toEqual([4])

  fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
  await waitFor(() => expect(apiRequest).toHaveBeenCalledTimes(4))
  expect(apiRequest.mock.calls[3][1].body).toEqual({ level: 'advanced' })
})

it('removes all collaborators with a cover using the actual multipart service and CSRF preparation', async () => {
  apiRequest
    .mockResolvedValueOnce({ data: course })
    .mockResolvedValue({ data: { ...course, additional_coaches: [] } })
  const select = await openEditor()
  await waitFor(() => expect(select.disabled).toBe(false))
  choose(select, [])
  const cover = new File(['fixture'], 'cover.png', { type: 'image/png' })
  fireEvent.change(screen.getByLabelText('Portada del catálogo'), {
    target: { files: [cover] },
  })
  fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
  await screen.findByText('Curso actualizado.')

  const [path, request] = apiRequest.mock.calls[1]
  expect(path).toBe('/courses/7')
  expect(request.method).toBe('POST')
  expect(request.body.get('_method')).toBe('PATCH')
  expect(request.body.get('additional_coach_ids')).toBe('[]')
  expect(request.body.get('coach_id')).toBeNull()
  expect(request.body.get('cover').name).toBe('cover.png')
  expect(prepareCsrf).toHaveBeenCalledTimes(1)
  expect(selected(select)).toEqual([])
})

it('retries loading, requires oversized inherited teams to shrink and keeps indexed errors after a failed save', async () => {
  const more = [5, 6, 7].map((id) => ({ id, name: `Coach ${id}` }))
  const inherited = [first, second, more[0], more[1]]
  apiRequest.mockResolvedValue({
    data: { ...course, additional_coaches: inherited },
  })
  getSpecialtyCoaches
    .mockRejectedValueOnce(new Error('Network'))
    .mockResolvedValue(page([owner, first, second, ...more]))
  const select = await openEditor()
  fireEvent.click(await screen.findByRole('button', { name: 'Reintentar' }))
  await waitFor(() => expect(select.disabled).toBe(false))
  expect(selected(select)).toEqual([3, 4, 5, 6])
  fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
  await screen.findByText(
    'Reduce la selección a un máximo de tres colaboradores.',
  )
  expect(apiRequest).toHaveBeenCalledTimes(1)

  choose(select, [3, 4, 5, 6, 7])
  expect(selected(select)).toEqual([3, 4, 5, 6])
  choose(select, [3, 4, 5])
  apiRequest.mockRejectedValueOnce(
    Object.assign(new Error('Validation'), {
      status: 422,
      errors: {
        'additional_coach_ids.1': [
          'Este Coach ya no pertenece a la especialidad.',
        ],
      },
    }),
  )
  fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
  await screen.findByText('Este Coach ya no pertenece a la especialidad.')
  expect(selected(select)).toEqual([3, 4, 5])
  expect(select.getAttribute('aria-invalid')).toBe('true')
  expect(screen.getByRole('button', { name: 'Guardar cambios' }).disabled).toBe(
    false,
  )
})
