import styles from './CourseCard.module.scss'
import CoachCard from './CoachCard.jsx'
import { Link } from 'react-router'

const currency = new Intl.NumberFormat('es-ES', {
  style: 'currency',
  currency: 'EUR',
})

export default function CourseCard({ course, children }) {
  const price = Number(course.price)

  return (
    <article
      className={styles.card}
      aria-labelledby={`course-${course.id}-title`}
    >
      <Link
        to={`/courses/${course.id}`}
        className={styles.media}
        aria-label={`Ver detalles de ${course.title}`}
      >
        {course.cover_url && (
          <img
            src={course.cover_url}
            alt=""
            loading="lazy"
            decoding="async"
            width={640}
            height={320}
          />
        )}
      </Link>

      <div className={styles.content}>
        <p>
          Curso #{course.id} - {course.specialty.name}
        </p>

        <h2 id={`course-${course.id}-title`}>
          <Link to={`/courses/${course.id}`}>{course.title}</Link>
        </h2>

        <p className={styles.description}>{course.description}</p>
        <CoachCard coach={course.coach} />

        <p className={styles.price}>
          {price === 0 ? 'Gratuito' : currency.format(price)}
        </p>

        {children}
      </div>
    </article>
  )
}
