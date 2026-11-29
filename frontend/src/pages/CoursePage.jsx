import { useEffect, useRef, useState } from 'react'
import { Link, useParams } from 'react-router'

import Button from '../components/Button.jsx'
import CoachCard from '../components/CoachCard.jsx'
import { useToasts } from '../components/ToastProvider.jsx'
import { useAuth } from '../context/AuthContext.jsx'

import { getPublicCourse } from '../services/courses.js'
import {
  enrollInCourse,
  getEnrollments,
  withdrawEnrollment,
} from '../services/enrollments.js'

import styles from './CoursePage.module.scss'

const levels = {
  beginner: 'Principiante',
  advanced: 'Avanzado',
  expert: 'Experto',
}

const currency = new Intl.NumberFormat('es-ES', {
  style: 'currency',
  currency: 'EUR',
})

export default function CoursePage() {
  const { courseId } = useParams()

  return <CourseDetail key={courseId} courseId={courseId} />
}

function CourseDetail({ courseId }) {
  const { user, status: authStatus } = useAuth()

  const [course, setCourse] = useState(null)
  const [status, setStatus] = useState('loading')
  const [reload, setReload] = useState(0)

  useEffect(() => {
    let active = true

    getPublicCourse(courseId)
      .then((result) => {
        if (!active) return

        setCourse(result)
        setStatus('ready')
      })
      .catch((error) => {
        if (!active) return

        setStatus(error.status === 404 ? 'missing' : 'error')
      })

    return () => {
      active = false
    }
  }, [courseId, reload])

  function retry() {
    setStatus('loading')
    setReload((current) => current + 1)
  }

  if (status !== 'ready') {
    return (
      <section className={styles.page} aria-busy={status === 'loading'}>
        <Link to="/courses">Volver a cursos</Link>

        {status === 'loading' && <p role="status">Cargando curso…</p>}

        {status === 'missing' && (
          <>
            <h1>Curso no disponible</h1>
            <p>Este curso no existe o ya no está publicado.</p>
          </>
        )}

        {status === 'error' && (
          <>
            <h1>No se pudo cargar el curso</h1>
            <p role="alert">
              Se ha producido un error al consultar la información.
            </p>
            <Button onClick={retry}>Reintentar</Button>
          </>
        )}
      </section>
    )
  }

  const price = Number(course.price)
  const headerImage = course.banner_url || course.cover_url

  return (
    <div className={styles.page}>
      <Link to="/courses">Volver a cursos</Link>

      <article className={styles.card} aria-labelledby="course-title">
        {headerImage && (
          <div className={styles.coverFrame}>
            <img
              className={styles.cover}
              src={headerImage}
              alt=""
              width={2100}
              height={900}
              decoding="async"
            />
          </div>
        )}

        <header className={styles.header}>
          <p className={styles.eyebrow}>Curso #{course.id}</p>

          <h1 id="course-title">{course.title}</h1>

          <dl className={styles.facts}>
            <div>
              <dt>Categoría</dt>
              <dd>{course.category?.name ?? 'Sin categoría'}</dd>
            </div>

            <div>
              <dt>Videojuego o materia</dt>
              <dd>{course.specialty.name}</dd>
            </div>

            <div>
              <dt>Nivel</dt>
              <dd>{levels[course.level] ?? 'Sin clasificar'}</dd>
            </div>

            <div>
              <dt>Precio</dt>
              <dd>{price === 0 ? 'Gratuito' : currency.format(price)}</dd>
            </div>
          </dl>
        </header>

        <div className={styles.body}>
          <div className={styles.sections}>
            <section
              className={styles.section}
              aria-labelledby="course-description-title"
            >
              <h2 id="course-description-title">Sobre este curso</h2>
              <p className={styles.description}>{course.description}</p>
            </section>

            {authStatus === 'loading' && (
              <p role="status">Comprobando sesión…</p>
            )}

            {authStatus === 'error' && (
              <p role="alert">
                No se pudo comprobar la sesión. Puedes volver a intentarlo desde{' '}
                <Link to="/account">Mi cuenta</Link>.
              </p>
            )}

            {authStatus === 'ready' && !user && price === 0 && (
              <Link to="/account">Inicia sesión para inscribirte</Link>
            )}

            {user?.role === 'Student' && (
              <StudentEnrollment key={user.id} course={course} />
            )}
          </div>

          <aside
            className={styles.section}
            aria-labelledby="course-teachers-title"
          >
            <h2 id="course-teachers-title">Equipo docente</h2>

            <div className={styles.section}>
              <h3>Responsable</h3>

              <CoachCard
                coach={course.coach}
                variant="course"
                className={styles.teacherCard}
              />
            </div>
          </aside>

          {course.additional_coaches.length > 0 && (
            <section
              className={`${styles.section} ${styles.collaborators}`}
              aria-labelledby="course-collaborators-title"
            >
              <h3 id="course-collaborators-title">Colaboradores</h3>

              <div className={styles.collaboratorGrid}>
                {course.additional_coaches.map((coach) => (
                  <CoachCard
                    key={coach.id}
                    coach={coach}
                    variant="course"
                    className={styles.teacherCard}
                  />
                ))}
              </div>
            </section>
          )}
        </div>
      </article>
    </div>
  )
}

function StudentEnrollment({ course }) {
  const { notify } = useToasts()

  const [enrollmentId, setEnrollmentId] = useState(null)
  const [status, setStatus] = useState('loading')

  const [reload, setReload] = useState(0)
  const [pending, setPending] = useState(false)

  const mounted = useRef(false)
  const saving = useRef(false)

  useEffect(() => {
    let active = true
    mounted.current = true

    getEnrollments([course.id])
      .then((response) => {
        if (!active) return

        const enrollment = response.data.find(
          (item) => item.course_id === course.id,
        )

        setEnrollmentId(enrollment?.id ?? null)
        setStatus('ready')
      })
      .catch(() => {
        if (active) setStatus('error')
      })

    return () => {
      active = false
      mounted.current = false
    }
  }, [course.id, reload])

  function retry() {
    if (saving.current) return

    setStatus('loading')
    setReload((current) => current + 1)
  }

  async function handleEnrollment() {
    if (saving.current || status !== 'ready') return

    if (
      enrollmentId &&
      !window.confirm(
        `¿Quieres darte de baja del curso #${course.id}: «${course.title}»?`,
      )
    ) {
      return
    }

    saving.current = true
    setPending(true)

    try {
      if (enrollmentId) {
        await withdrawEnrollment(enrollmentId)

        if (!mounted.current) return

        setEnrollmentId(null)
        notify('success', `Te has dado de baja de «${course.title}».`)
      } else {
        const enrollment = await enrollInCourse(course.id)

        if (!mounted.current) return

        setEnrollmentId(enrollment.id)
        notify('success', `Inscripción confirmada en «${course.title}».`)
      }
    } catch (error) {
      if (!mounted.current) return

      setStatus('error')

      notify(
        [404, 422].includes(error.status) ? 'warning' : 'error',
        [401, 419].includes(error.status)
          ? 'La sesión ha caducado. Vuelve a iniciar sesión.'
          : error.status === 404
            ? 'El curso o la inscripción ya no está disponible.'
            : error.status === 422
              ? 'Este curso no admite una nueva inscripción gratuita.'
              : 'No se pudo completar la operación. Inténtalo de nuevo.',
      )
    } finally {
      saving.current = false

      if (mounted.current) setPending(false)
    }
  }

  return (
    <section
      className={styles.section}
      aria-labelledby="course-enrollment-title"
      aria-busy={status === 'loading' || pending}
    >
      <h2 id="course-enrollment-title">Inscripción</h2>

      {status === 'loading' && <p role="status">Consultando tu inscripción…</p>}

      {status === 'error' && (
        <>
          <p role="alert">No se pudo confirmar el estado de tu inscripción.</p>
          <Button variant="secondary" disabled={pending} onClick={retry}>
            Reintentar inscripción
          </Button>
        </>
      )}

      {status === 'ready' && (
        <>
          {enrollmentId && (
            <>
              <p>Ya estás inscrito en este curso.</p>
              <Link to={`/courses/${course.id}/classroom`}>
                Entrar al curso
              </Link>
            </>
          )}

          {enrollmentId || Number(course.price) === 0 ? (
            <Button
              variant={enrollmentId ? 'secondary' : 'primary'}
              disabled={pending}
              onClick={handleEnrollment}
            >
              {pending
                ? 'Procesando…'
                : enrollmentId
                  ? 'Darme de baja'
                  : 'Inscribirme'}
            </Button>
          ) : (
            <p>La inscripción a cursos de pago todavía no está disponible.</p>
          )}
        </>
      )}
    </section>
  )
}
