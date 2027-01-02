// Drives the sign-up role fields in headless Chrome: the page file is given, the reading comes back as JSON.
// Runs the page with its script, with typing and picking, and again with scripts switched off.
export default async function (context, file) {
  const out = {};
  const read = (tab) => tab.evaluate(() => {
    const box = (role) => document.querySelector('[data-role-note="' + role + '"]');
    const shown = (el) => !!el && !el.hidden && el.getBoundingClientRect().height > 0;
    return {
      teacherBox: shown(box('teacher')),
      writerBox: shown(box('writer')),
      okLine: shown(document.querySelector('[data-role-ok="employer"]')),
      posted: [...new FormData(document.querySelector('form')).entries()].filter(([k]) => k.startsWith('signup_role_note[')).map(([, v]) => v),
      counter: document.querySelector('[data-role-note="teacher"] [data-max]').textContent,
    };
  });

  const tab = await context.newPage();
  await tab.goto('file://' + file);
  out.start = await read(tab);
  await tab.click('input[value="teacher"]');
  await tab.type('[data-role-note="teacher"] textarea', 'Abé');
  out.typed = await read(tab);
  out.teacher = out.typed;
  await tab.click('input[value="employer"]');
  out.employer = await read(tab);
  await tab.click('input[value="member"]');
  out.member = await read(tab);
  await tab.close();

  const off = await context.newPage();
  await off.setJavaScriptEnabled(false);
  await off.goto('file://' + file);
  await off.click('input[value="teacher"]');
  await off.type('[data-role-note="teacher"] textarea', 'My course');
  await off.type('[data-role-note="writer"] textarea', 'My story');
  out.noScript = await read(off);
  out.noScript.query = await off.evaluate(() => new URLSearchParams(new FormData(document.querySelector('form'))).toString());
  return JSON.stringify(out);
}
