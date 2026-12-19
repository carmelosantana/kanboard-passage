// The Passage tools against the trip page and the booking task. Started by mcp.sh.
import assert from 'node:assert/strict';
import {call, checkTools, denied, seed, web} from './mcp-client.mjs';

const project_id = seed.project;
const read = (as, action, args) => call(as, 'passage_read', action, args);
const write = (as, action, args) => call(as, 'passage_write', action, args);
const flight = {kind: 'flight', title: 'TP 201', origin: 'Lisbon', destination: 'Café Newark', start: '2031-07-14 09:40', start_zone: 'Europe/Lisbon',
    end: '2031-07-14 12:35', end_zone: 'America/New_York'};
await checkTools('passage', 'create_trip', {project_id, title: 'Summer'});

const created = await write('member', 'create_trip', {project_id, title: 'Sun & sea', note: 'Two weeks', request_key: 'summer'});
const trip_id = created.item.id;
assert.deepEqual(await write('member', 'create_trip', {project_id, title: 'Sun & sea', request_key: 'summer'}), created);
const added = await write('member', 'add_stop', {trip_id, ...flight, request_key: 'out'});
const stop_id = added.item.id;
assert.deepEqual([added.item.start_local, added.item.end_local, added.item.booking], ['2031-07-14T09:40:00+01:00', '2031-07-14T12:35:00-04:00', 'needed']);
assert.deepEqual(await write('member', 'add_stop', {trip_id, ...flight, request_key: 'out'}), added);
const home = await write('member', 'add_stop', {trip_id, kind: 'flight', origin: 'Tokyo', destination: 'Honolulu', start: '2031-07-20 21:00',
    start_zone: 'Asia/Tokyo', end: '2031-07-20 09:30', end_zone: 'Pacific/Honolulu', booking: 'none'});
const seen = await read('reader', 'get', {trip_id});
assert.deepEqual([seen.item, seen.items, seen.to_book, seen.next_segment_id, seen.next_offset], [created.item, [added.item, home.item], [stop_id], stop_id, null]);
assert.deepEqual((await read('viewer', 'list', {project_id})).items.map(({id, segments, to_book}) => [id, segments, to_book]), [[trip_id, 2, 1]]);
console.log('PASS plan a trip once, add flights across zones, read what is still to book');

const open = await web('member');
const page = () => open({controller: 'PassageController', action: 'show', plugin: 'Passage', project_id, trip_id});
let text = await page();
assert.ok(text.includes('Sun & sea') && text.includes('TP 201') && text.includes('Café Newark') && /9:40.*12:35/.test(text), 'the page shows the flight');
assert.ok(text.includes('Still to book'));
assert.equal((await write('member', 'set_booking', {trip_id, stop_id, booking: 'booked'})).item.booking, 'booked');
assert.deepEqual((await read('member', 'get', {trip_id})).to_book, []);
const needed = await write('member', 'set_booking', {trip_id, stop_id, booking: 'needed'});
const revision = needed.item.revision;
const booked = await write('member', 'create_booking_task', {trip_id, stop_id, revision});
const task_id = booked.item.task_id;
assert.ok(task_id > 0 && booked.item.task_open, JSON.stringify(booked));
assert.deepEqual(await write('member', 'create_booking_task', {trip_id, stop_id, revision}), booked);
const task = await open({controller: 'TaskViewController', action: 'show', project_id, task_id});
assert.ok(task.includes('Book: TP 201 (flight)') && task.includes('Mon 14 Jul 2031, 09:40 WEST (Europe/Lisbon)'), 'the task has the flight');
const later = await write('member', 'update_stop', {trip_id, stop_id, revision: booked.item.revision, start: '2031-07-14 10:15'});
assert.deepEqual([later.item.start_local, later.item.end_local, later.item.task_id], ['2031-07-14T10:15:00+01:00', added.item.end_local, task_id]);
assert.match((await write('member', 'update_stop', {trip_id, stop_id, revision: 1, title: 'Late'})).error, /changed since that revision/);
assert.equal((await write('member', 'update_trip', {trip_id, revision: 1, title: 'Sun'})).item.note, 'Two weeks');
text = await page();
assert.ok(text.includes('10:15') && text.includes('#' + task_id));
console.log('PASS mark a booking, create one task, move the start; the trip page and the task show the same');

const rules = {create_trip: {project_id, title: 'x'}, update_trip: {trip_id, revision: 2, title: 'x'}, archive_trip: {trip_id}, restore_trip: {trip_id},
    add_stop: {trip_id, ...flight}, update_stop: {trip_id, stop_id, revision: later.item.revision, title: 'x'}, set_booking: {trip_id, stop_id, booking: 'none'},
    create_booking_task: {trip_id, stop_id, revision: later.item.revision}};
for (const as of ['viewer', 'stranger', 'boss']) {
    for (const [action, args] of Object.entries(rules)) assert.deepEqual(await write(as, action, args), denied, as + ' ' + action);
}
for (const as of ['stranger', 'boss']) {
    assert.deepEqual(await read(as, 'list', {project_id}), denied);
    assert.deepEqual(await read(as, 'get', {trip_id}), denied);
}
assert.deepEqual(await read('member', 'get', {trip_id: 99999}), denied);
assert.deepEqual(await write('member', 'set_booking', {trip_id, stop_id: 99999, booking: 'none'}), denied);
assert.match((await write('member', 'add_stop', {trip_id, ...flight, start: '2031-03-30 01:30', end: ''})).error, /^start: 01:30 does not exist/);
assert.deepEqual((await read('member', 'get', {trip_id})).items, [later.item, home.item]);
assert.equal((await write('member', 'archive_trip', {trip_id})).item.status, 'archived');
assert.match((await write('member', 'add_stop', {trip_id, ...flight})).error, /Restore the trip/);
assert.deepEqual((await read('member', 'list', {project_id, status: 'archived'})).items.map(({id}) => id), [trip_id]);
assert.equal((await write('member', 'restore_trip', {trip_id})).item.status, 'active');
console.log('PASS a viewer cannot write, a stranger and an app admin are denied, archiving locks the trip');
