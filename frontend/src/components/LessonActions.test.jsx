import {
  act,
  cleanup,
  fireEvent,
  render,
  screen,
  waitFor,
} from '@testing-library/react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import LessonActions from './LessonActions.jsx'
import { deleteLesson, updateLesson } from '../services/lessons.js'

const { notify } = vi.hoisted(() => ({ notify: vi.fn() }))
vi.mock('./ToastProvider.jsx', () => ({ useToasts: () => ({ notify }) }))
vi.mock('../services/lessons.js', () => ({
  updateLesson: vi.fn(),
  deleteLesson: vi.fn(),
}))

const lesson = {
  id: 8,
  title: 'Ángulos',
  body: 'Original',
  video: null,
  images: [],
  content_mode: 'legacy',
  can_edit: true,
  can_delete: true,
}

function open(overrides = {}) {
  const props = {
    courseId: '7',
    topicId: 11,
    unitId: 41,
    lesson,
    disabled: false,
    onLockChange: vi.fn(),
    onChanged: vi.fn(),
    ...overrides,
  }
  return { ...render(<LessonActions {...props} />), ...props }
}

beforeEach(() => {
  vi.resetAllMocks()
  vi.spyOn(window, 'confirm').mockReturnValue(true)
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
})

it('disables unchanged and reverted edits and sends only the changed field once', async () => {
  let finish
  updateLesson.mockImplementation(
    () =>
      new Promise((resolve) => {
        finish = resolve
      }),
  )
  const view = open()
  fireEvent.click(
    screen.getByRole('button', { name: 'Editar la lección Ángulos' }),
  )
  const form = screen.getByRole('form', { name: 'Editar lección' })
  const title = screen.getByLabelText('Título')
  const save = screen.getByRole('button', { name: 'Guardar cambios' })
  expect(save.matches(':disabled')).toBe(true)
  fireEvent.change(title, { target: { value: 'New' } })
  expect(save.matches(':disabled')).toBe(false)
  fireEvent.change(title, { target: { value: 'Ángulos' } })
  expect(save.matches(':disabled')).toBe(true)
  fireEvent.change(title, { target: { value: ' New ' } })
  fireEvent.submit(form)
  fireEvent.submit(form)
  expect(updateLesson).toHaveBeenCalledTimes(1)
  expect(updateLesson).toHaveBeenCalledWith('7', 11, 41, 8, { title: 'New' })
  expect(title.matches(':disabled')).toBe(true)
  await act(async () => {
    finish({ ...lesson, title: 'New' })
  })
  expect(view.onChanged).toHaveBeenCalledTimes(1)
  expect(view.onLockChange).toHaveBeenLastCalledWith(false)
  expect(notify).toHaveBeenCalledWith('success', 'Lección actualizada.')
})

it('cancels editing without a request and releases the shared lock', () => {
  const view = open()
  fireEvent.click(
    screen.getByRole('button', { name: 'Editar la lección Ángulos' }),
  )
  fireEvent.change(screen.getByLabelText('Texto'), {
    target: { value: 'Unsaved' },
  })
  fireEvent.click(screen.getByRole('button', { name: 'Cancelar' }))
  expect(view.onLockChange).toHaveBeenLastCalledWith(false)
  expect(screen.queryByRole('form')).toBeNull()
  expect(updateLesson).not.toHaveBeenCalled()
  fireEvent.click(
    screen.getByRole('button', { name: 'Editar la lección Ángulos' }),
  )
  expect(screen.getByLabelText('Texto').value).toBe('Original')
})

it('keeps entered data, field errors and the shared editing lock after a 422', async () => {
  updateLesson.mockRejectedValue({
    status: 422,
    errors: { video_url: ['Vídeo no admitido.'] },
  })
  const view = open()
  fireEvent.click(
    screen.getByRole('button', { name: 'Editar la lección Ángulos' }),
  )
  fireEvent.change(screen.getByLabelText('Enlace del vídeo'), {
    target: { value: 'https://invalid.example/video' },
  })
  fireEvent.submit(screen.getByRole('form'))
  await screen.findByText('Vídeo no admitido.')
  expect(screen.getByLabelText('Enlace del vídeo').value).toBe(
    'https://invalid.example/video',
  )
  expect(
    screen.getByLabelText('Enlace del vídeo').getAttribute('aria-invalid'),
  ).toBe('true')
  expect(screen.getByLabelText('Texto').matches(':disabled')).toBe(false)
  expect(view.onLockChange).toHaveBeenLastCalledWith(true)
  expect(view.onChanged).not.toHaveBeenCalled()
})

it('edits the title of a block lesson without sending empty legacy content', async () => {
  updateLesson.mockResolvedValue({ ...lesson, title: 'New' })
  open({
    lesson: {
      ...lesson,
      content_mode: 'blocks',
      body: null,
      blocks: [{ type: 'text', body: '**Keep**' }],
    },
  })
  fireEvent.click(
    screen.getByRole('button', { name: 'Editar la lección Ángulos' }),
  )
  expect(screen.queryByLabelText('Texto')).toBeNull()
  fireEvent.change(screen.getByLabelText('Título'), {
    target: { value: 'New' },
  })
  fireEvent.submit(screen.getByRole('form'))
  await waitFor(() =>
    expect(updateLesson).toHaveBeenCalledWith('7', 11, 41, 8, { title: 'New' }),
  )
})

it('requires confirmation and refreshes the parent only after confirmed deletion', async () => {
  let finish
  deleteLesson.mockImplementation(
    () =>
      new Promise((resolve) => {
        finish = resolve
      }),
  )
  const view = open()
  window.confirm.mockReturnValueOnce(false)
  fireEvent.click(
    screen.getByRole('button', { name: 'Eliminar la lección Ángulos' }),
  )
  expect(deleteLesson).not.toHaveBeenCalled()
  expect(view.onLockChange).not.toHaveBeenCalled()
  fireEvent.click(
    screen.getByRole('button', { name: 'Eliminar la lección Ángulos' }),
  )
  fireEvent.click(
    screen.getByRole('button', { name: 'Eliminar la lección Ángulos' }),
  )
  expect(deleteLesson).toHaveBeenCalledTimes(1)
  expect(view.onChanged).not.toHaveBeenCalled()
  await act(async () => {
    finish(null)
  })
  expect(view.onChanged).toHaveBeenCalledTimes(1)
  expect(view.onLockChange).toHaveBeenLastCalledWith(false)
  expect(notify).toHaveBeenCalledWith('success', 'Lección eliminada.')
})

it('exits the stale editor and refreshes when the server reports a content conflict', async () => {
  updateLesson.mockRejectedValue({ status: 409 })
  const view = open()
  fireEvent.click(
    screen.getByRole('button', { name: 'Editar la lección Ángulos' }),
  )
  fireEvent.change(screen.getByLabelText('Texto'), {
    target: { value: 'Changed' },
  })
  fireEvent.submit(screen.getByRole('form'))
  await waitFor(() => expect(screen.queryByRole('form')).toBeNull())
  expect(view.onChanged).toHaveBeenCalledTimes(1)
  expect(view.onLockChange).toHaveBeenLastCalledWith(false)
  expect(notify).toHaveBeenCalledWith('error', expect.any(String))
})
