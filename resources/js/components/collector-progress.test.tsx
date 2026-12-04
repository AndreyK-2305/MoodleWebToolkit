import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { CollectorProgress } from './collector-progress';
import type { CollectorProgressReport } from './collector-progress';

const report: CollectorProgressReport = {
    stage: 'course-backups',
    completed_courses: 12,
    total_courses: 40,
    failed_courses: 0,
    pending_courses: 27,
    active_workers: 1,
    estimated_remaining_seconds: 3900,
    package_ready: false,
    workers: [
        { worker: 1, position: 13, course_id: 104, course_elapsed_seconds: 90 },
    ],
};

describe('CollectorProgress', () => {
    it('distinguishes reused courses from newly created courses', () => {
        const html = renderToStaticMarkup(
            <CollectorProgress
                report={{
                    ...report,
                    completed_courses: 693,
                    total_courses: 784,
                    reused_courses: 692,
                    created_courses: 1,
                }}
                active
            />,
        );
        expect(html).toContain('693 de 784');
        expect(html).toContain('Reutilizados: 692');
        expect(html).toContain('Nuevos: 1');
    });
    it('shows the active course and the estimate reported by the collector', () => {
        const html = renderToStaticMarkup(
            <CollectorProgress report={report} active />,
        );
        expect(html).toContain('12 de 40');
        expect(html).toContain('Curso 13 de 40');
        expect(html).toContain('ID 104');
        expect(html).toContain('1 h 5 min');
        expect(html).toContain('2 min en este curso');
        expect(html).toContain('En espera');
    });

    it('waits for an estimate while the first courses are running', () => {
        const html = renderToStaticMarkup(
            <CollectorProgress
                report={{ ...report, estimated_remaining_seconds: null }}
                active
            />,
        );
        expect(html).toContain('Calculando con los primeros cursos…');
    });

    it('hides the old remaining time and active courses when the operation stops', () => {
        const html = renderToStaticMarkup(
            <CollectorProgress report={report} active={false} />,
        );
        expect(html).toContain('12 de 40');
        expect(html).not.toContain('Tiempo restante estimado');
        expect(html).not.toContain('Curso 13');
    });

    it('does not restart the estimate after all courses have been exported', () => {
        const html = renderToStaticMarkup(
            <CollectorProgress
                report={{
                    ...report,
                    completed_courses: 40,
                    estimated_remaining_seconds: null,
                    workers: [],
                }}
                active
            />,
        );
        expect(html).toContain('40 de 40');
        expect(html).not.toContain('Tiempo restante estimado');
        expect(html).not.toContain('Calculando');
    });
});
