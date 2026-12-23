<script>
(() => {
  const form = document.getElementById('sbapiform');
  if (!form || typeof window.simbriefsubmit !== 'function') return;

  const submit = HTMLFormElement.prototype.submit.bind(form);
  const token = @json($token);
  const baseCargo = form.elements.namedItem('cargo');
  const basePax = form.elements.namedItem('pax');
  const baseAircraftData = form.elements.namedItem('acdata');
  let preparing = false;

  function replace(name, value) {
    let field = form.elements.namedItem(name);
    if (!field) {
      field = document.createElement('input');
      field.type = 'hidden';
      field.name = name;
      form.appendChild(field);
    }
    const previous = field.value;
    field.value = value;
    return () => {
      if ((name === 'cargo' && !baseCargo) || (name === 'pax' && !basePax)) {
        field.remove();
      } else {
        field.value = previous;
      }
    };
  }

  // phpVMS opens the native SimBrief popup before calling form.submit().
  form.submit = async function () {
    if (preparing) return;
    preparing = true;
    const buttons = Array.from(form.querySelectorAll('[onclick*="simbriefsubmit"]')).filter(button => !button.disabled);
    buttons.forEach(button => { button.disabled = true; });
    const restore = [];
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 14000);
    try {
      const formData = new FormData(form);
      const aircraftData = baseAircraftData && JSON.parse(baseAircraftData.value.replace(/'/g, '"'));
      const response = await fetch(@json(route('interlinebridge.payload.prepare')), {
        method: 'POST',
        credentials: 'same-origin',
        signal: controller.signal,
        headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': @json(csrf_token())},
        body: JSON.stringify({
          token,
          origin: formData.get('orig'),
          destination: formData.get('dest'),
          registration: formData.get('reg'),
          timestamp: formData.getAll('timestamp').pop(),
          type: formData.get('type'),
          units: formData.get('units'),
          cargo: formData.get('cargo') ?? '0',
          pax: formData.get('pax'),
          manualzfw: formData.get('manualzfw'),
        }),
      });
      const fields = response.ok ? await response.json() : {};
      const current = new FormData(form);
      const unchanged = ['orig', 'dest', 'reg', 'type', 'units', 'cargo', 'pax', 'manualzfw', 'acdata']
        .every(name => current.get(name) === formData.get(name));
      if (typeof fields.cargo === 'string' && aircraftData && unchanged) {
        aircraftData.paxwgt = fields.paxwgt;
        aircraftData.bagwgt = fields.bagwgt;
        restore.push(replace('acdata', JSON.stringify(aircraftData)));
        restore.push(replace('pax', fields.pax));
        restore.push(replace('cargo', fields.cargo));
      }
    } catch (error) {
      console.warn('Interline payload preparation was unavailable.');
    } finally {
      clearTimeout(timeout);
      try {
        for (const name of ['timestamp', 'apicode', 'outputpage']) {
          const fields = form.querySelectorAll('input[name="' + name + '"]');
          Array.from(fields).slice(0, -1).forEach(field => field.remove());
        }
        submit();
      } finally {
        restore.forEach(reset => reset());
        buttons.forEach(button => { button.disabled = false; });
        preparing = false;
      }
    }
  };
})();
</script>
