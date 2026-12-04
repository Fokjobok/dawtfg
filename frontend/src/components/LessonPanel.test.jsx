import {
  act,
  cleanup,
  fireEvent,
  render,
  screen,
  waitFor,
  within,
} from '@testing-library/react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import LessonPanel from './LessonPanel.jsx'
import {
  createLesson,
  deleteLesson,
  getLessons,
  updateLesson,
} from '../services/lessons.js'

const { notify } = vi.hoisted(() => ({ notify: vi.fn() }))

vi.mock('./ToastProvider.jsx', () => ({ useToasts: () => ({ notify }) }))
vi.mock('../services/lessons.js', () => ({
  getLessons: vi.fn(),
  createLesson: vi.fn(),
  updateLesson: vi.fn(),
  deleteLesson: vi.fn(),
}))

const lesson = {
  id: 8,
  title: 'Ángulos',
  body: 'Texto de prueba',
  position: 1,
  author: { id: 2, name: 'Coach' },
  video: null,
}
const props = {
  courseId: '7',
  topicId: 11,
  unit: { id: 41, title: 'Movimiento' },
}

function response(data = [], canCreate = true) {
  return {
    data: data.map((item) => ({
      ...item,
      blocks: item.blocks ?? [
        ...(item.body
          ? [
              {
                type: 'text',
                body: item.body,
                body_format: item.body_format ?? 'plain',
              },
            ]
          : []),
        ...(item.images ?? []).map((image) => ({ type: 'image', image })),
        ...(item.video ? [{ type: 'video', video: item.video }] : []),
      ],
    })),
    meta: { last_page: 1 },
    context: { can_create: canCreate },
  }
}

beforeEach(() => {
  vi.resetAllMocks()
  getLessons.mockResolvedValue(response())
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
})

it('shows students literal text and video without creation controls', async () => {
  getLessons.mockResolvedValue(
    response(
      [
        {
          ...lesson,
          body: '<script>example</script> **literal**',
          video: {
            provider: 'youtube',
            url: 'https://www.youtube.com/watch?v=M7lc1UVf-VE',
            embed_url: 'https://www.youtube-nocookie.com/embed/M7lc1UVf-VE',
          },
        },
      ],
      false,
    ),
  )
  const { container } = render(<LessonPanel {...props} />)

  await screen.findByText('<script>example</script> **literal**')
  expect(container.querySelector('script')).toBeNull()
  expect(screen.queryByRole('form', { name: 'Crear lección' })).toBeNull()
  expect(screen.getByTitle(/^Vídeo de Ángulos/).getAttribute('src')).toBe(
    'https://www.youtube-nocookie.com/embed/M7lc1UVf-VE',
  )
  expect(
    screen
      .getByRole('link', { name: 'Abrir vídeo en YouTube' })
      .getAttribute('href'),
  ).toBe('https://www.youtube.com/watch?v=M7lc1UVf-VE')
})

it('blocks duplicate submits, preserves pending fields and refreshes the list and parent after success', async () => {
  let finish
  createLesson.mockImplementation(
    () =>
      new Promise((resolve) => {
        finish = resolve
      }),
  )
  const onCreated = vi.fn()
  render(<LessonPanel {...props} onCreated={onCreated} />)
  const form = await screen.findByRole('form', { name: 'Crear lección' })
  fireEvent.change(screen.getByLabelText('Título'), {
    target: { value: ' Ángulos ' },
  })
  fireEvent.change(screen.getByLabelText('Texto'), {
    target: { value: ' Texto de prueba ' },
  })
  fireEvent.submit(form)
  fireEvent.submit(form)

  expect(createLesson).toHaveBeenCalledTimes(1)
  expect(createLesson).toHaveBeenCalledWith('7', 11, 41, {
    title: 'Ángulos',
    body: 'Texto de prueba',
    video_url: null,
  })
  expect(screen.getByLabelText('Texto').matches(':disabled')).toBe(true)
  getLessons.mockResolvedValue(response([lesson]))
  await act(async () => {
    finish(lesson)
  })

  await screen.findByRole('heading', { name: '1. Ángulos' })
  await waitFor(() => expect(screen.getByLabelText('Título').value).toBe(''))
  expect(onCreated).toHaveBeenCalledTimes(1)
  expect(getLessons).toHaveBeenCalledTimes(2)
  expect(notify).toHaveBeenCalledWith(
    'success',
    'Lección creada correctamente.',
  )
})

it('keeps entered data and associates validation errors with the video field', async () => {
  createLesson.mockRejectedValue({
    status: 422,
    errors: { video_url: ['Enlace no admitido.'] },
  })
  render(<LessonPanel {...props} />)
  const form = await screen.findByRole('form', { name: 'Crear lección' })
  fireEvent.change(screen.getByLabelText('Título'), {
    target: { value: 'Vídeo' },
  })
  fireEvent.change(screen.getByLabelText('Enlace del vídeo'), {
    target: { value: 'https://invalid.example/video' },
  })
  fireEvent.submit(form)

  await screen.findByText('Enlace no admitido.')
  expect(screen.getByLabelText('Título').value).toBe('Vídeo')
  expect(
    screen.getByLabelText('Enlace del vídeo').getAttribute('aria-invalid'),
  ).toBe('true')
  expect(screen.getByLabelText('Enlace del vídeo').matches(':disabled')).toBe(
    false,
  )
  expect(notify).toHaveBeenCalledWith(
    'error',
    'Revisa los campos de la lección.',
  )
})

it('rechecks capabilities after creation permission is revoked', async () => {
  createLesson.mockRejectedValue({ status: 403 })
  render(<LessonPanel {...props} />)
  const form = await screen.findByRole('form', { name: 'Crear lección' })
  fireEvent.change(screen.getByLabelText('Título'), {
    target: { value: 'Denied' },
  })
  fireEvent.change(screen.getByLabelText('Texto'), {
    target: { value: 'Text' },
  })
  getLessons.mockResolvedValue(response([], false))
  fireEvent.submit(form)

  await waitFor(() =>
    expect(screen.queryByRole('form', { name: 'Crear lección' })).toBeNull(),
  )
  expect(getLessons).toHaveBeenCalledTimes(2)
})

it('does not notify from a closed panel but refreshes the parent after an already submitted save', async () => {
  let finish
  createLesson.mockImplementation(
    () =>
      new Promise((resolve) => {
        finish = resolve
      }),
  )
  const onCreated = vi.fn()
  const view = render(<LessonPanel {...props} onCreated={onCreated} />)
  const form = await screen.findByRole('form', { name: 'Crear lección' })
  fireEvent.change(screen.getByLabelText('Título'), {
    target: { value: 'Ángulos' },
  })
  fireEvent.change(screen.getByLabelText('Texto'), {
    target: { value: 'Text' },
  })
  fireEvent.submit(form)
  view.unmount()
  await act(async () => {
    finish(lesson)
  })

  expect(onCreated).toHaveBeenCalledTimes(1)
  expect(notify).not.toHaveBeenCalled()
})

it('renders authorized actions and locks creation, sibling actions and pagination while editing', async () => {
  const editable = {
    ...lesson,
    content_mode: 'legacy',
    can_edit: true,
    can_delete: true,
    images: [],
  }
  getLessons.mockResolvedValue({
    ...response([
      editable,
      { ...editable, id: 9, title: 'Cobertura', position: 2 },
    ]),
    meta: { last_page: 2 },
  })
  render(<LessonPanel {...props} />)
  fireEvent.click(
    await screen.findByRole('button', { name: 'Editar la lección Ángulos' }),
  )

  const creation = screen.getByRole('form', { name: 'Crear lección' })
  expect(within(creation).getByLabelText('Título').matches(':disabled')).toBe(
    true,
  )
  expect(
    screen
      .getByRole('button', { name: 'Editar la lección Cobertura' })
      .matches(':disabled'),
  ).toBe(true)
  expect(
    screen.getByRole('button', { name: 'Siguiente' }).matches(':disabled'),
  ).toBe(true)
  fireEvent.click(screen.getByRole('button', { name: 'Cancelar' }))
  expect(within(creation).getByLabelText('Título').matches(':disabled')).toBe(
    false,
  )
  expect(
    screen
      .getByRole('button', { name: 'Editar la lección Cobertura' })
      .matches(':disabled'),
  ).toBe(false)
  expect(
    screen.getByRole('button', { name: 'Siguiente' }).matches(':disabled'),
  ).toBe(false)
  expect(updateLesson).not.toHaveBeenCalled()
  expect(deleteLesson).not.toHaveBeenCalled()
})

it('updates an authorized lesson and reloads the reader and parent count', async () => {
  const editable = {
    ...lesson,
    content_mode: 'legacy',
    can_edit: true,
    can_delete: true,
    images: [],
  }
  const updated = { ...editable, title: 'Ángulos revisados' }
  getLessons.mockResolvedValue(response([editable]))
  updateLesson.mockResolvedValue(updated)
  const onCreated = vi.fn()
  render(<LessonPanel {...props} onCreated={onCreated} />)
  fireEvent.click(
    await screen.findByRole('button', { name: 'Editar la lección Ángulos' }),
  )
  const editing = screen.getByRole('form', { name: 'Editar lección' })
  fireEvent.change(within(editing).getByLabelText('Título'), {
    target: { value: 'Ángulos revisados' },
  })
  getLessons.mockResolvedValue(response([updated]))
  fireEvent.submit(editing)

  await screen.findByRole('heading', { name: '1. Ángulos revisados' })
  expect(updateLesson).toHaveBeenCalledWith('7', 11, 41, 8, {
    title: 'Ángulos revisados',
  })
  expect(screen.queryByRole('form', { name: 'Editar lección' })).toBeNull()
  expect(onCreated).toHaveBeenCalledTimes(1)
  expect(getLessons).toHaveBeenCalledTimes(2)
  expect(document.activeElement).toBe(
    screen.getByRole('heading', { name: 'Lecciones de Movimiento' })
      .parentElement,
  )
})

it('confirms authorized deletion and returns to a valid page when the last lesson disappears', async () => {
  const editable = {
    ...lesson,
    content_mode: 'legacy',
    can_edit: true,
    can_delete: true,
    images: [],
  }
  getLessons.mockImplementation((_course, _topic, _unit, page) =>
    Promise.resolve({
      ...response([editable]),
      meta: { last_page: 2, current_page: page },
    }),
  )
  deleteLesson.mockResolvedValue(null)
  vi.spyOn(window, 'confirm').mockReturnValue(true)
  const onCreated = vi.fn()
  render(<LessonPanel {...props} onCreated={onCreated} />)
  await screen.findByRole('button', { name: 'Eliminar la lección Ángulos' })
  fireEvent.click(screen.getByRole('button', { name: 'Siguiente' }))
  await waitFor(() =>
    expect(getLessons).toHaveBeenLastCalledWith('7', 11, 41, 2),
  )
  await screen.findByRole('button', { name: 'Eliminar la lección Ángulos' })
  getLessons.mockResolvedValue(response([]))
  fireEvent.click(
    screen.getByRole('button', { name: 'Eliminar la lección Ángulos' }),
  )

  await screen.findByText('Este apartado todavía no tiene lecciones.')
  expect(deleteLesson).toHaveBeenCalledWith('7', 11, 41, 8)
  expect(onCreated).toHaveBeenCalledTimes(1)
  expect(getLessons).toHaveBeenLastCalledWith('7', 11, 41, 1)
  expect(screen.queryByRole('button', { name: 'Siguiente' })).toBeNull()
})
