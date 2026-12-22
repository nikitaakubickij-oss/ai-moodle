
export interface CourseTopic {
  id: string;
  name: string;
  lectures: number;
  practice: number;
  selfStudy: number;
}

export interface CourseCompetency {
  id: string;
  code: string;
  description: string;
}

export type ControlType =
  | 'exam'
  | 'credit'
  | 'graded-credit';

export interface CourseIR {
  revision?: number;
  warnings?: string[];
  reviewedAt?: string;
  id: string;
  discipline: string;
  department: string;
  semester: number;
  controlType: ControlType;
  topics: CourseTopic[];
  competencies: CourseCompetency[];
  sourceFileName: string | null;
  updatedAt: string;
}
