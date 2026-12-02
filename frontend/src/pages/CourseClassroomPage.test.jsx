import {
  act,
  cleanup,
  fireEvent,
  render,
  screen,
  waitFor,
  within,
} from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import CourseClassroomPage from './CourseClassroomPage.jsx'
import * as outline from '../services/courseOutline.js'

const { notify } = vi.hoisted(() => ({ notify: vi.fn() }))

vi.mock('../components/ToastProvider.jsx', () => ({
  useToasts: () => ({ notify }),
}))

vi.mock('../services/courseOutline.js', () => ({
  OUTLINE_PAGE_SIZE: 20,
  getClassroom: vi.fn(),
  getCourseTopics: vi.fn(),
  getCourseUnits: vi.fn(),
  createCourseTopic: vi.fn(),
  createCourseUnit: vi.fn(),
  updateCourseTopic: vi.fn(),
  updateCourseUnit: vi.fn(),
  deleteCourseTopic: vi.fn(),
  deleteCourseUnit: vi.fn(),
}))

const topic = { id: 11, title: 'Fundamentos', position: 1, units_count: 1 }
const unit = { id: 41, title: 'Movimiento', position: 1 }

function response(data, page = 1, lastPage = 1, total = data.length) {
  return { data, meta: { current_page: page, last_page: lastPage, total } }
}

function openPage(canManage = true, canDelete = true) {
  outline.getClassroom.mockResolvedValue({
    id: 7,
    title: 'Curso de prueba',
    status: 'published',
    can_manage: canManage,
    can_delete_outline: canDelete,
  })

  return render(
    <MemoryRouter initialEntries={['/courses/7/classroom']}>
      <Routes>
        <Route
          path="/courses/:courseId/classroom"
          element={<CourseClassroomPage />}
        />
      </Routes>
    </MemoryRouter>,
  )
}

beforeEach(() => {
  vi.resetAllMocks()
  outline.getCourseTopics.mockResolvedValue(response([topic]))
  outline.getCourseUnits.mockResolvedValue(response([unit]))
  vi.spyOn(window, 'confirm').mockReturnValue(true)
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
})

it('lets students read the outline without mutation controls', async () => {
  openPage(false, false)
  fireEvent.click(await screen.findByRole('button', { name: '1. Fundamentos' }))

  await screen.findByText('1. Movimiento')
  expect(screen.queryByRole('button', { name: /^Editar/ })).toBeNull()
  expect(screen.queryByRole('button', { name: /^Borrar/ })).toBeNull()
  expect(screen.queryByRole('textbox')).toBeNull()
})

it('offers editing to collaborators while hiding deletion', async () => {
  openPage(true, false)

  await screen.findByRole('button', { name: 'Editar la unidad Fundamentos' })
  expect(screen.queryByRole('button', { name: /^Borrar/ })).toBeNull()
})

it('rejects unchanged edits and refreshes the selected unit heading after renaming', async () => {
  const updated = { ...topic, title: 'Fundamentos revisados' }
  outline.updateCourseTopic.mockResolvedValue(updated)
  outline.getCourseTopics
    .mockResolvedValueOnce(response([topic]))
    .mockResolvedValue(response([updated]))
  openPage()

  fireEvent.click(await screen.findByRole('button', { name: '1. Fundamentos' }))
  await screen.findByRole('heading', { name: 'Apartados de Fundamentos' })
  fireEvent.click(
    screen.getByRole('button', { name: 'Editar la unidad Fundamentos' }),
  )

  const field = screen.getByLabelText('Nombre de la unidad')
  const save = screen.getByRole('button', { name: 'Guardar cambios' })
  expect(document.activeElement).toBe(field)
  expect(save.disabled).toBe(true)
  fireEvent.submit(field.closest('form'))
  expect(outline.updateCourseTopic).not.toHaveBeenCalled()

  fireEvent.change(field, { target: { value: 'Otro nombre' } })
  expect(save.disabled).toBe(false)
  fireEvent.change(field, { target: { value: topic.title } })
  expect(save.disabled).toBe(true)
  fireEvent.change(field, { target: { value: updated.title } })
  fireEvent.click(save)

  await screen.findByRole('heading', {
    name: 'Apartados de Fundamentos revisados',
  })
  expect(outline.updateCourseTopic).toHaveBeenCalledExactlyOnceWith('7', 11, {
    title: updated.title,
    position: 1,
  })
  await waitFor(() => expect(outline.getCourseTopics).toHaveBeenCalledTimes(2))
  expect(document.activeElement).toBe(
    screen.getByRole('region', { name: 'Unidades' }),
  )
})

it('cancels editing without saving and restores the creation form', async () => {
  openPage()
  fireEvent.click(
    await screen.findByRole('button', { name: 'Editar la unidad Fundamentos' }),
  )
  fireEvent.change(screen.getByLabelText('Nombre de la unidad'), {
    target: { value: 'Sin guardar' },
  })
  fireEvent.click(screen.getByRole('button', { name: 'Cancelar' }))

  expect(screen.getByLabelText('Nombre de la unidad').value).toBe('')
  expect(screen.queryByRole('spinbutton')).toBeNull()
  expect(screen.getByRole('button', { name: 'Crear unidad' }).disabled).toBe(
    true,
  )
  expect(outline.updateCourseTopic).not.toHaveBeenCalled()
})

it('blocks duplicate submissions and follows a moved unit across pagination', async () => {
  const initial = { ...topic, units_count: 0 }
  const moved = { ...initial, position: 21 }
  outline.getCourseTopics.mockImplementation((_courseId, page) =>
    Promise.resolve(response(page === 2 ? [moved] : [initial], page, 2, 21)),
  )
  let finish
  outline.updateCourseTopic.mockImplementation(
    () =>
      new Promise((resolve) => {
        finish = resolve
      }),
  )
  openPage()
  fireEvent.click(
    await screen.findByRole('button', { name: 'Editar la unidad Fundamentos' }),
  )
  fireEvent.change(screen.getByLabelText('Posición'), {
    target: { value: '21' },
  })

  const form = screen.getByLabelText('Posición').closest('form')
  fireEvent.submit(form)
  fireEvent.submit(form)
  expect(outline.updateCourseTopic).toHaveBeenCalledTimes(1)
  expect(screen.getByRole('button', { name: 'Cancelar' }).disabled).toBe(true)
  expect(
    screen.getByRole('button', { name: 'Borrar la unidad Fundamentos' })
      .disabled,
  ).toBe(true)
  expect(screen.getByRole('button', { name: 'Siguiente' }).disabled).toBe(true)

  await act(async () => finish(moved))
  await screen.findByRole('button', { name: '21. Fundamentos' })
  expect(outline.getCourseTopics).toHaveBeenLastCalledWith('7', 2)
})

it('saves an apartado through its parent route and refreshes its list', async () => {
  const updated = { ...unit, title: 'Movimiento avanzado' }
  outline.updateCourseUnit.mockResolvedValue(updated)
  outline.getCourseUnits
    .mockResolvedValueOnce(response([unit]))
    .mockResolvedValue(response([updated]))
  openPage(true, false)
  fireEvent.click(await screen.findByRole('button', { name: '1. Fundamentos' }))
  fireEvent.click(
    await screen.findByRole('button', {
      name: 'Editar el apartado Movimiento',
    }),
  )
  fireEvent.change(screen.getByLabelText('Nombre del apartado'), {
    target: { value: updated.title },
  })
  fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

  await screen.findByText('1. Movimiento avanzado')
  expect(outline.updateCourseUnit).toHaveBeenCalledExactlyOnceWith(
    '7',
    11,
    41,
    {
      title: updated.title,
      position: 1,
    },
  )
  expect(outline.updateCourseTopic).not.toHaveBeenCalled()
})

it('keeps edits and field errors when the server rejects the update', async () => {
  outline.updateCourseTopic.mockRejectedValue(
    Object.assign(new Error('Validation'), {
      status: 422,
      errors: { position: ['La posición está fuera del temario actual.'] },
    }),
  )
  openPage()
  fireEvent.click(
    await screen.findByRole('button', { name: 'Editar la unidad Fundamentos' }),
  )
  fireEvent.change(screen.getByLabelText('Nombre de la unidad'), {
    target: { value: 'Conservar este nombre' },
  })
  fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

  await screen.findByText('La posición está fuera del temario actual.')
  expect(screen.getByLabelText('Nombre de la unidad').value).toBe(
    'Conservar este nombre',
  )
  expect(screen.getByLabelText('Posición').getAttribute('aria-invalid')).toBe(
    'true',
  )
  expect(screen.getByRole('button', { name: 'Guardar cambios' }).disabled).toBe(
    false,
  )
  expect(outline.getCourseTopics).toHaveBeenCalledTimes(1)
})

it('preserves creation and confirmed deletion with selection and focus updates', async () => {
  const created = { id: 21, title: 'Inicio', position: 1, units_count: 0 }
  outline.getCourseTopics
    .mockResolvedValueOnce(response([]))
    .mockResolvedValueOnce(response([created]))
    .mockResolvedValue(response([]))
  outline.getCourseUnits.mockResolvedValue(response([]))
  outline.createCourseTopic.mockResolvedValue(created)
  outline.deleteCourseTopic.mockResolvedValue(undefined)
  openPage()
  await screen.findByText('Todavía no hay unidades.')
  fireEvent.change(screen.getByLabelText('Nombre de la unidad'), {
    target: { value: 'Inicio' },
  })
  fireEvent.click(screen.getByRole('button', { name: 'Crear unidad' }))

  await screen.findByRole('heading', { name: 'Apartados de Inicio' })
  expect(outline.createCourseTopic).toHaveBeenCalledExactlyOnceWith(
    '7',
    'Inicio',
  )
  fireEvent.click(
    await screen.findByRole('button', { name: 'Borrar la unidad Inicio' }),
  )

  await screen.findByText('Todavía no hay unidades.')
  expect(outline.deleteCourseTopic).toHaveBeenCalledExactlyOnceWith('7', 21)
  expect(window.confirm).toHaveBeenCalledWith(expect.stringContaining('Inicio'))
  expect(
    screen.queryByRole('heading', { name: 'Apartados de Inicio' }),
  ).toBeNull()
  const panel = screen.getByRole('region', { name: 'Unidades' })
  expect(within(panel).getByLabelText('Nombre de la unidad').value).toBe('')
  expect(document.activeElement).toBe(panel)
})
