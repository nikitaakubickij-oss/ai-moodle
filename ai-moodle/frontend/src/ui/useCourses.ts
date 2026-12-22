import {useCallback, useEffect, useState} from 'react';
import {api} from '../integration/api';
import type {Category, Course} from '../integration/api';

/** Курсы, которые пользователь может редактировать, и категории, где может создавать. */
export function useCourses(withCategories = false) {
  const [courses, setCourses] = useState<Course[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const reload = useCallback(() => {
    setLoading(true); setError('');
    Promise.all([
      api<{courses: Course[]}>('courses'),
      withCategories ? api<{categories: Category[]}>('categories') : Promise.resolve({categories: []}),
    ]).then(([a, b]) => { setCourses(a.courses); setCategories(b.categories); })
      .catch(e => setError(e instanceof Error ? e.message : 'Не удалось загрузить курсы'))
      .finally(() => setLoading(false));
  }, [withCategories]);
  useEffect(() => { reload(); }, [reload]);
  return {courses, categories, loading, error, reload};
}
