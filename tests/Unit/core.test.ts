import { expect, test } from 'vitest';
import fixtures from '../../docs/film-review/acceptance.json';
import {
    sourceFrame,
    Journal,
    transcript,
    estimate,
    output,
    input,
    candidate,
    type Role,
} from '../../resources/js/review/core';

test.each(fixtures.frame_cases)('$clip at $media_us', (c) =>
    expect(sourceFrame(c.clip as Role, c.media_us, true)).toBe(c.expected_source_frame),
);
test('unmapped and invalid positions stay empty', () => {
    for (const role of ['A', 'B', 'C', 'D'] as Role[]) {
        expect(sourceFrame(role, 1, false)).toBeNull();
        for (const t of [-1, NaN, Infinity, 1.5, 50000000]) expect(sourceFrame(role, t, true)).toBeNull();
    }
});
test('exclusive rates and cumulative usage', () => {
    const c = fixtures.cost_cases,
        j = new Journal();
    expect(estimate(204, 204000, 0)).toBe(c.expected_video_micro_usd);
    expect(estimate(564, 204000, 0)).toBe(c.expected_total_micro_usd);
    expect(estimate(180, 180000, 0)).toBe(210000);
    expect(estimate(60, 60000, 60)).toBe(20000);
    c.cumulative_usage_seconds.forEach((seconds) => j.push({ type: 'session.usage.updated', seconds }));
    expect(j.seconds).toBe(c.expected_cumulative_seconds);
});
test('raw deltas, deduplication, isolation and no fabricated end evidence', () => {
    const j = new Journal();
    j.push({ type: 'first', media_us: 500 });
    j.push({ type: output, event_id: 'one', media_us: null, delta: ' 描述 ' });
    j.push({ type: input, delta: '作者' });
    j.push({ type: output, event_id: 'one', delta: '重复' });
    j.push({ type: 'ended', media_us: 12000000 });
    j.push({ type: output, delta: '描述 ' });
    expect(transcript(j.events)).toBe(' 描述 描述 ');
    expect(transcript(new Journal().events)).toBe('');
    expect(candidate(j.events, j.events[1])).toBe(500);
    expect(candidate(j.events, j.events.at(-1)!)).toBeNull();
});
test('P1–P3 cannot carry P4 fields', async () => {
    const { draftFields } = await import('../../resources/js/review/core');
    for (let round = 1; round <= 5; round++)
        expect(draftFields(round, 'mock', '作者与片名', true)).toEqual({ round, mode: 'mock' });
    expect(draftFields(6, 'mock', '本轮问题', true)).toMatchObject({
        hypotheses: '本轮问题',
        confirmed: true,
    });
});
