import { useEffect, useRef, useState } from 'react'

import Button from './Button.jsx'
import FormField from './FormField.jsx'
import { useToasts } from './ToastProvider.jsx'
import { deleteLesson, updateLesson } from '../services/lessons.js'

import styles from './LessonPanel.module.scss'

export default function LessonActions({
  courseId,
  topicId,
  unitId,
  lesson,
  disabled,
  onLockChange,
  onChanged,
}) {
  const { notify } = useToasts()
  const [editing, setEditing] = useState(false)
  const [pending, setPending] = useState(false)
  const [errors, setErrors] = useState({})
  const [form, setForm] = useState({
    title: '',
    body: '',
    video_url: '',
  })

  const mounted = useRef(false)
  const saving = useRef(false)
  const formRef = useRef(null)

  useEffect(() => {
    mounted.current = true

    return () => {
      mounted.current = false
    }
  }, [])

  const legacy = lesson.content_mode === 'legacy'
  const prefix = `edit-lesson-${lesson.id}`
  const changes = {}

  if (form.title.trim() !== lesson.title) {
    changes.title = form.title.trim()
  }

  if (legacy && (form.body.trim() || null) !== lesson.body) {
    changes.body = form.body.trim() || null
  }

  if (
    legacy &&
    (form.video_url.trim() || null) !== (lesson.video?.url ?? null)
  ) {
    changes.video_url = form.video_url.trim() || null
  }

  const canSave =
    Boolean(form.title.trim()) &&
    Object.keys(changes).length > 0 &&
    (!legacy ||
      Boolean(
        form.body.trim() || form.video_url.trim() || lesson.images?.length,
      ))

  function startEditing() {
    if (disabled || saving.current || !lesson.can_edit) return

    setForm({
      title: lesson.title,
      body: lesson.body ?? '',
      video_url: lesson.video?.url ?? '',
    })
    setErrors({})
    setEditing(true)
    onLockChange(true)

    requestAnimationFrame(() => {
      formRef.current?.querySelector('input')?.focus()
    })
  }

  function handleChange(event) {
    const { name, value } = event.target
    setForm((current) => ({ ...current, [name]: value }))
  }

  async function mutate(remove) {
    if (disabled || saving.current) return
    if (remove && (editing || !lesson.can_delete)) return
    if (!remove && (!editing || !lesson.can_edit || !canSave)) return

    if (
      remove &&
      !window.confirm(
        `¿Eliminar la lección «${lesson.title}»? También se borrará su contenido.`,
      )
    ) {
      return
    }

    saving.current = true
    setPending(true)
    setErrors({})
    onLockChange(true)

    try {
      if (remove) {
        await deleteLesson(courseId, topicId, unitId, lesson.id)
      } else {
        await updateLesson(courseId, topicId, unitId, lesson.id, changes)
      }

      onLockChange(false)
      onChanged()

      if (!mounted.current) return

      setEditing(false)
      notify('success', remove ? 'Lección eliminada.' : 'Lección actualizada.')
    } catch (error) {
      if (!mounted.current) return

      setErrors(error.errors || {})

      if (remove || [401, 403, 404, 409].includes(error.status)) {
        setEditing(false)
        onLockChange(false)
      }

      if ([401, 403, 404, 409].includes(error.status)) {
        onChanged()
      }

      notify(
        'error',
        error.status === 422
          ? 'Revisa los campos de la lección.'
          : 'No se pudo completar la operación. Recarga los datos e inténtalo de nuevo.',
      )
    } finally {
      saving.current = false
      if (mounted.current) setPending(false)
    }
  }

  return (
    <>
      {!editing && (
        <div className={styles.actions}>
          {lesson.can_edit && (
            <Button
              variant="secondary"
              disabled={disabled || pending}
              onClick={startEditing}
              aria-label={`Editar la lección ${lesson.title}`}
            >
              Editar
            </Button>
          )}

          {lesson.can_delete && (
            <Button
              variant="secondary"
              disabled={disabled || pending}
              onClick={() => mutate(true)}
              aria-label={`Eliminar la lección ${lesson.title}`}
            >
              {pending ? 'Eliminando…' : 'Eliminar'}
            </Button>
          )}
        </div>
      )}

      {editing && (
        <form
          ref={formRef}
          className={styles.form}
          aria-label="Editar lección"
          aria-busy={pending}
          onSubmit={(event) => {
            event.preventDefault()
            mutate(false)
          }}
        >
          <fieldset className={styles.fields} disabled={disabled || pending}>
            <legend>Editar lección</legend>

            <FormField
              id={`${prefix}-title`}
              name="title"
              label="Título"
              required
              maxLength={150}
              value={form.title}
              onChange={handleChange}
              errors={errors.title}
            />

            {legacy && (
              <>
                <FormField
                  as="textarea"
                  id={`${prefix}-body`}
                  name="body"
                  label="Texto"
                  rows={6}
                  maxLength={30000}
                  value={form.body}
                  onChange={handleChange}
                  errors={errors.body}
                />

                <FormField
                  id={`${prefix}-video`}
                  name="video_url"
                  label="Enlace del vídeo"
                  type="url"
                  maxLength={2048}
                  value={form.video_url}
                  onChange={handleChange}
                  errors={errors.video_url}
                />
              </>
            )}

            {errors.content?.length > 0 && (
              <p role="alert">{errors.content.join(' ')}</p>
            )}

            <div className={styles.actions}>
              <Button type="submit" disabled={!canSave}>
                {pending ? 'Guardando…' : 'Guardar cambios'}
              </Button>

              <Button
                variant="secondary"
                onClick={() => {
                  setEditing(false)
                  setErrors({})
                  onLockChange(false)
                }}
              >
                Cancelar
              </Button>
            </div>
          </fieldset>
        </form>
      )}
    </>
  )
}
