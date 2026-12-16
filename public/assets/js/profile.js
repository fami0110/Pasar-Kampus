(() => {
	const modalElement = document.getElementById('avatarModal');
	const image = document.getElementById('avatarCropperImage');
	const stage = document.getElementById('avatarStage');
	const drop = document.getElementById('avatarDrop');
	const fileInput = document.getElementById('avatarFileInput');
	const resetButton = document.getElementById('avatarReset');
	const saveButton = document.getElementById('avatarSave');
	const removeButton = document.getElementById('avatarRemove');
	if (!modalElement || !stage || !image || !drop || !fileInput || !saveButton || !removeButton) return;

	const endpoint = modalElement.dataset.endpoint;
	const savedSrc = (modalElement.dataset.avatar || '').trim();
	const CROP_SIZE = 512;
	const WEBP_QUALITY = 0.85;
	let cropper = null;
	let objectUrl = null;

	const template = `
		<cropper-canvas background>
			<cropper-image rotatable scalable skewable translatable initial-fit="cover" min-fit="cover" max-inset="0"></cropper-image>
			<cropper-shade hidden></cropper-shade>
			<cropper-handle action="move" plain></cropper-handle>
			<cropper-selection aspect-ratio="1" movable resizable min-inset="0">
				<cropper-grid role="grid" bordered covered></cropper-grid>
				<cropper-crosshair centered></cropper-crosshair>
				<cropper-handle action="move" theme-color="rgba(255, 255, 255, 0.35)"></cropper-handle>
				<cropper-handle action="n-resize"></cropper-handle>
				<cropper-handle action="e-resize"></cropper-handle>
				<cropper-handle action="s-resize"></cropper-handle>
				<cropper-handle action="w-resize"></cropper-handle>
				<cropper-handle action="ne-resize"></cropper-handle>
				<cropper-handle action="nw-resize"></cropper-handle>
				<cropper-handle action="se-resize"></cropper-handle>
				<cropper-handle action="sw-resize"></cropper-handle>
			</cropper-selection>
		</cropper-canvas>`;

	const syncFooter = () => {
		// Hapus only makes sense for a photo saved in the database.
		removeButton.hidden = savedSrc === '';
	};

	const setBusy = (busy) => {
		saveButton.disabled = busy || cropper === null;
		removeButton.disabled = busy;
		resetButton.disabled = busy;
	};

	const post = async (formData) => {
		// The handler answers 303; following it would consume the one-shot flash,
		// so keep the redirect manual and let the reload render it.
		await fetch(endpoint, { method: 'POST', body: formData, redirect: 'manual' });
		window.location.reload();
	};

	const showEmpty = () => {
		if (cropper) {
			cropper.destroy();
			cropper = null;
		}
		if (objectUrl) {
			URL.revokeObjectURL(objectUrl);
			objectUrl = null;
		}
		image.removeAttribute('src');
		fileInput.value = '';
		drop.hidden = false;
		drop.classList.remove('is-dragover');
		resetButton.hidden = true;
		saveButton.disabled = true;
		syncFooter();
	};

	// A coverage-based box would size itself to the image, which is larger than the
	// canvas once the image covers it, so the box is placed explicitly instead.
	const centerSelection = async () => {
		if (!cropper) return;
		const cropperImage = cropper.getCropperImage();
		const selection = cropper.getCropperSelection();
		if (!cropperImage || !selection) return;
		await cropperImage.$ready().catch(() => {});
		const canvas = cropperImage.parentElement;
		if (!canvas) return;
		const size = Math.round(Math.min(canvas.clientWidth, canvas.clientHeight) * 0.8);
		selection.$change(
			Math.round((canvas.clientWidth - size) / 2),
			Math.round((canvas.clientHeight - size) / 2),
			size,
			size
		);
	};

	const showCrop = async (src) => {
		if (cropper) {
			cropper.destroy();
			cropper = null;
		}
		image.src = src;
		await image.decode().catch(() => {});
		cropper = Cropper.createCropper(image, { template });
		await centerSelection();
		drop.hidden = true;
		resetButton.hidden = false;
		saveButton.disabled = false;
		syncFooter();
	};

	const loadFile = async (file) => {
		if (!file || !file.type.startsWith('image/')) return;
		if (objectUrl) URL.revokeObjectURL(objectUrl);
		objectUrl = URL.createObjectURL(file);
		await showCrop(objectUrl);
	};

	modalElement.addEventListener('shown.bs.modal', () => {
		if (savedSrc !== '') {
			showCrop(savedSrc);
		} else {
			showEmpty();
		}
	});

	modalElement.addEventListener('hidden.bs.modal', () => {
		showEmpty();
	});

	fileInput.addEventListener('change', () => {
		loadFile(fileInput.files && fileInput.files[0]);
	});

	resetButton.addEventListener('click', showEmpty);

	let dragDepth = 0;
	stage.addEventListener('dragenter', (event) => {
		event.preventDefault();
		dragDepth += 1;
		drop.hidden = false;
		drop.classList.add('is-dragover');
	});
	stage.addEventListener('dragover', (event) => {
		event.preventDefault();
		if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy';
	});
	stage.addEventListener('dragleave', () => {
		dragDepth = Math.max(0, dragDepth - 1);
		if (dragDepth > 0) return;
		drop.classList.remove('is-dragover');
		// A saved or staged crop keeps the dropzone hidden until the next drag.
		if (cropper) drop.hidden = true;
	});
	stage.addEventListener('drop', (event) => {
		event.preventDefault();
		dragDepth = 0;
		drop.classList.remove('is-dragover');
		loadFile(event.dataTransfer && event.dataTransfer.files[0]);
	});

	saveButton.addEventListener('click', async () => {
		if (!cropper) return;
		const selection = cropper.getCropperSelection();
		if (!selection) return;
		setBusy(true);
		try {
			const canvas = await selection.$toCanvas({ width: CROP_SIZE, height: CROP_SIZE });
			const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/webp', WEBP_QUALITY));
			if (!blob) throw new Error('Gagal membuat gambar.');
			const data = new FormData();
			data.append('target', 'avatar');
			data.append('avatar', blob, 'avatar.webp');
			await post(data);
		} catch (error) {
			console.error('Avatar crop failed:', error);
			alert('Gagal memproses foto profil. Coba foto lain.');
			setBusy(false);
		}
	});

	if (removeButton) {
		removeButton.addEventListener('click', async () => {
			setBusy(true);
			const data = new FormData();
			data.append('target', 'avatar');
			data.append('remove', '1');
			await post(data);
		});
	}
})();

/* Domisili pickers: same search-select as the onboarding wizard, fed by the
   daftar-wilayah-indonesia dataset and locked to Kota Malang like /my. Runs
   independently of the avatar modal above. */
(() => {
	const form = document.getElementById('profile-form');
	const districtInput = document.getElementById('profile-district');
	const districtList = document.getElementById('districtList');
	const districtValue = document.getElementById('districtValue');
	const subdistrictInput = document.getElementById('profile-subdistrict');
	const subdistrictList = document.getElementById('subdistrictList');
	const subdistrictValue = document.getElementById('subdistrictValue');

	if (!form || !districtInput || !subdistrictInput || !window.pkCombobox) {
		return;
	}

	const WILAYAH_SRC = form.dataset.wilayah;
	if (!WILAYAH_SRC) {
		return;
	}

	const KOTA_MALANG = '3573';
	let wilayahPromise = null;

	const loadWilayah = () => {
		if (!wilayahPromise) {
			wilayahPromise = import(WILAYAH_SRC);
		}
		return wilayahPromise;
	};

	const districtBox = window.pkCombobox(
		districtInput,
		districtList,
		districtValue,
		'Tidak ada kecamatan yang cocok.'
	);
	const subdistrictBox = window.pkCombobox(
		subdistrictInput,
		subdistrictList,
		subdistrictValue,
		'Tidak ada desa/kelurahan yang cocok.'
	);

	const kecamatanByNama = {};

	const loadKelurahan = (nama) => {
		const kode = kecamatanByNama[nama];
		if (!kode) {
			return Promise.resolve([]);
		}
		return loadWilayah().then((wilayah) =>
			wilayah.desa(kode).map((desa) => desa.nama).sort()
		);
	};

	const applyKelurahan = (nama) => {
		subdistrictInput.disabled = true;
		subdistrictInput.placeholder = 'Memuat desa/kelurahan';
		loadKelurahan(nama).then((names) => {
			if (districtBox.selected() !== nama) {
				return;
			}
			subdistrictBox.setItems(names);
			const hasItems = names.length > 0 || subdistrictValue.value !== '';
			subdistrictInput.disabled = !hasItems;
			subdistrictInput.placeholder = hasItems ? 'Cari desa/kelurahan' : 'Pilih kecamatan dulu';
		}).catch((error) => {
			console.error(error);
			subdistrictInput.placeholder = 'Wilayah tidak tersedia';
		});
	};

	districtInput.addEventListener('combobox:select', (event) => {
		subdistrictBox.clear();
		applyKelurahan(event.detail);
	});

	loadWilayah().then((wilayah) => {
		wilayah.kecamatan(KOTA_MALANG).forEach((kecamatan) => {
			kecamatanByNama[kecamatan.nama] = kecamatan.kode;
		});
		districtBox.setItems(Object.keys(kecamatanByNama).sort());

		const savedDistrict = districtBox.selected();
		if (savedDistrict !== '') {
			applyKelurahan(savedDistrict);
		} else {
			subdistrictInput.disabled = true;
			subdistrictInput.placeholder = 'Pilih kecamatan dulu';
		}
	}).catch((error) => {
		console.error(error);
		districtInput.placeholder = 'Wilayah tidak tersedia';
	});
})();

/* Campus picker: the same search-select the onboarding wizard uses, fed by the
   campuses table so a free-typed name can never be submitted. */
(() => {
	const input = document.getElementById('profile-campus');
	const list = document.getElementById('campusList');
	const hidden = document.getElementById('campusValue');
	const data = document.getElementById('campusData');

	if (!input || !list || !hidden || !data || !window.pkCombobox) {
		return;
	}

	let campuses = [];
	try {
		campuses = JSON.parse(data.textContent || '[]');
	} catch (error) {
		console.error(error);
		return;
	}

	const campusBox = window.pkCombobox(input, list, hidden, 'Tidak ada kampus yang cocok.');
	campusBox.setItems(campuses);

	// A campus saved before the list existed may no longer be offered: keep the
	// text so the user sees what to correct, but clear the submitted value so
	// the field cannot post a name the backend will reject.
	if (hidden.value !== '' && campuses.indexOf(hidden.value) === -1) {
		hidden.value = '';
	}
})();

/* Default COD location map: mirrors step 5 of /my, fed by the current
   kecamatan/kelurahan and the same geocode proxy. */
(() => {
	const mapEl = document.getElementById('profileMap');
	const latInput = document.getElementById('profileMapLat');
	const lngInput = document.getElementById('profileMapLng');
	const hint = document.getElementById('profileMapHint');
	const areaLabelEl = document.getElementById('profileMapArea');
	const clearButton = document.getElementById('profileMapClear');
	const districtInput = document.getElementById('profile-district');
	const subdistrictInput = document.getElementById('profile-subdistrict');
	const districtValue = document.getElementById('districtValue');
	const subdistrictValue = document.getElementById('subdistrictValue');

	if (!mapEl || !latInput || !lngInput || !hint || !areaLabelEl || !clearButton || !districtValue || !subdistrictValue) {
		return;
	}

	if (!window.L) {
		hint.textContent = 'Peta tidak dapat dimuat.';
		return;
	}

	const defaultLat = Number(mapEl.dataset.defaultLat);
	const defaultLng = Number(mapEl.dataset.defaultLng);
	const geocode = mapEl.dataset.geocode || '';
	const savedLatRaw = (mapEl.dataset.lat || '').trim();
	const savedLngRaw = (mapEl.dataset.lng || '').trim();
	const savedLat = savedLatRaw === '' ? null : Number(savedLatRaw);
	const savedLng = savedLngRaw === '' ? null : Number(savedLngRaw);
	const hasSaved = savedLat !== null && savedLng !== null && Number.isFinite(savedLat) && Number.isFinite(savedLng);

	const AREA_STYLE = { color: '#f59e0b', weight: 2, fillColor: '#f59e0b', fillOpacity: 0.15 };
	const swal = window.Swal ? window.Swal.mixin({
		heightAuto: false,
		confirmButtonColor: '#1D356D',
		cancelButtonColor: '#64748B',
		reverseButtons: true,
		focusCancel: true
	}) : null;

	const map = L.map(mapEl, { scrollWheelZoom: false }).setView(
		hasSaved ? [savedLat, savedLng] : [defaultLat, defaultLng],
		hasSaved ? 16 : 12
	);
	// Scroll-zoom arms on interaction and disarms on any click outside the map,
	// so a wheel gesture aimed at the page still scrolls the page. Capture
	// phase is required: Leaflet stops propagation for clicks on markers and
	// controls, which would otherwise never reach the container. Focus
	// listeners also arm it, so a keyboard user gets it by tabbing in.
	const mapBox = map.getContainer();
	const armZoom = () => map.scrollWheelZoom.enable();
	const disarmZoom = () => map.scrollWheelZoom.disable();
	document.addEventListener('mousedown', (event) => {
		if (mapBox.contains(event.target)) {
			armZoom();
		} else {
			disarmZoom();
		}
	}, true);
	mapBox.addEventListener('focusin', armZoom);
	mapBox.addEventListener('focusout', (event) => {
		if (!mapBox.contains(event.relatedTarget)) {
			disarmZoom();
		}
	});
	L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
		maxZoom: 19,
		attribution: '&copy; OpenStreetMap'
	}).addTo(map);

	let marker = null;
	let dragOrigin = null;
	let areaLayer = null;
	let areaData = null;
	let areaLabel = '';
	let areaRequest = null;
	let areaSeq = 0;
	let confirming = false;

	const inRing = (lng, lat, ring) => {
		let inside = false;
		for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
			const [xi, yi] = ring[i];
			const [xj, yj] = ring[j];
			if ((yi > lat) !== (yj > lat) && lng < ((xj - xi) * (lat - yi)) / (yj - yi) + xi) {
				inside = !inside;
			}
		}
		return inside;
	};

	const inPolygon = (lng, lat, rings) => {
		if (!Array.isArray(rings) || rings.length === 0 || !inRing(lng, lat, rings[0])) return false;
		return !rings.slice(1).some((hole) => inRing(lng, lat, hole));
	};

	const isInsideArea = (lat, lng) => {
		if (!areaData) return true;
		const { geojson, bounds } = areaData;
		if (geojson) {
			const polygons = geojson.type === 'Polygon' ? [geojson.coordinates] : geojson.coordinates;
			return polygons.some((rings) => inPolygon(lng, lat, rings));
		}
		if (Array.isArray(bounds) && bounds.length === 2) {
			return lat >= bounds[0][0] && lat <= bounds[1][0] && lng >= bounds[0][1] && lng <= bounds[1][1];
		}
		return true;
	};

	const confirmOutside = () => {
		const text = 'Titik yang kamu set berada di luar area daerah kamu. Yakin untuk melanjutkan?';
		if (!swal) {
			return Promise.resolve(window.confirm(text));
		}
		return swal.fire({
			icon: 'warning',
			title: 'Titik di luar area',
			text: text,
			showCancelButton: true,
			confirmButtonText: 'Ya, lanjutkan',
			cancelButtonText: 'Batal'
		}).then((result) => result.isConfirmed);
	};

	const areaHint = () => (areaLabel === ''
		? 'Belum ada titik. Klik peta untuk menandai.'
		: 'Klik peta untuk menandai titik di dalam area.');

	const removeArea = () => {
		areaData = null;
		areaLabel = '';
		if (areaLayer) {
			map.removeLayer(areaLayer);
			areaLayer = null;
		}
		areaLabelEl.hidden = true;
		areaLabelEl.textContent = '';
	};

	const clearArea = () => {
		areaSeq += 1;
		areaRequest = null;
		removeArea();
	};

	const drawArea = (data) => {
		areaData = { geojson: data.geojson || null, bounds: data.bounds || null };
		areaLabel = data.label || '';

		if (areaLayer) {
			map.removeLayer(areaLayer);
			areaLayer = null;
		}

		if (data.geojson) {
			areaLayer = L.geoJSON(data.geojson, { style: AREA_STYLE, interactive: false }).addTo(map);
		} else if (Array.isArray(data.bounds) && data.bounds.length === 2) {
			areaLayer = L.rectangle(data.bounds, Object.assign({ interactive: false }, AREA_STYLE)).addTo(map);
		}

		areaLabelEl.hidden = areaLabel === '';
		areaLabelEl.textContent = areaLabel === '' ? '' : 'Area: ' + areaLabel;

		if (!marker) {
			if (areaLayer) {
				map.fitBounds(areaLayer.getBounds(), { padding: [16, 16], maxZoom: 16 });
			} else {
				map.setView([data.lat, data.lng], 14);
			}
			hint.textContent = areaHint();
		} else {
			const position = marker.getLatLng();
			hint.textContent = 'Titik: ' + position.lat.toFixed(5) + ', ' + position.lng.toFixed(5);
		}
	};

	const loadArea = () => {
		const parts = [];
		const kelurahan = (subdistrictValue.value || '').trim();
		const kecamatan = (districtValue.value || '').trim();
		if (kelurahan !== '') {
			parts.push(kelurahan);
		}
		if (kecamatan !== '') {
			parts.push(kecamatan);
		}

		if (parts.length === 0) {
			clearArea();
			if (!marker) {
				hint.textContent = areaHint();
			}
			return Promise.resolve();
		}

		parts.push('Malang', 'Jawa Timur', 'Indonesia');
		const query = parts.join(', ');
		const seq = ++areaSeq;

		const request = fetch(geocode + '?area=1&q=' + encodeURIComponent(query), {
			headers: { 'Accept': 'application/json' }
		}).then((response) => {
			if (!response.ok) {
				throw new Error('HTTP ' + response.status);
			}
			return response.json();
		}).then((data) => {
			if (seq !== areaSeq) {
				return;
			}
			if (!data || data.lat === undefined || data.lng === undefined) {
				throw new Error('empty');
			}
			drawArea(data);
		}).catch((error) => {
			if (seq !== areaSeq) {
				return;
			}
			console.error(error);
			removeArea();
			if (!marker) {
				hint.textContent = 'Area tidak ditemukan.';
			}
		}).finally(() => {
			if (seq === areaSeq) {
				areaRequest = null;
			}
		});
		areaRequest = request;
		return request;
	};

	const createMarker = (lat, lng) => {
		marker = L.marker([lat, lng], { draggable: true }).addTo(map);
		marker.on('dragstart', () => {
			const position = marker.getLatLng();
			dragOrigin = { lat: position.lat, lng: position.lng };
		});
		marker.on('dragend', () => {
			const position = marker.getLatLng();
			const origin = dragOrigin;
			dragOrigin = null;
			setPoint(position.lat, position.lng, { recenter: false, origin: origin });
		});
	};

	const applyPoint = (lat, lng, recenter) => {
		if (!marker) {
			createMarker(lat, lng);
		} else {
			marker.setLatLng([lat, lng]);
		}
		latInput.value = String(lat);
		lngInput.value = String(lng);
		hint.textContent = 'Titik: ' + lat.toFixed(5) + ', ' + lng.toFixed(5);
		clearButton.hidden = false;
		if (recenter) {
			map.setView([lat, lng], 16);
		}
	};

	/* A click outside the domisili area asks first, exactly like the meeting
	   point map on /pesanan/detail. Cancelling keeps the previous point. */
	async function setPoint(lat, lng, options = {}) {
		if (confirming) {
			return;
		}
		if (areaRequest) {
			try {
				await areaRequest;
			} catch (error) {
				// No area to compare against; the point is accepted.
			}
		}
		if (confirming) {
			return;
		}
		if (!isInsideArea(lat, lng)) {
			confirming = true;
			const proceed = await confirmOutside();
			confirming = false;
			if (!proceed) {
				if (options.origin && marker) {
					marker.setLatLng([options.origin.lat, options.origin.lng]);
				}
				return;
			}
		}
		applyPoint(lat, lng, options.recenter !== false);
	}

	clearButton.addEventListener('click', () => {
		if (marker) {
			map.removeLayer(marker);
			marker = null;
		}
		latInput.value = '';
		lngInput.value = '';
		clearButton.hidden = true;
		if (areaLayer) {
			map.fitBounds(areaLayer.getBounds(), { padding: [16, 16], maxZoom: 16 });
		} else {
			map.setView([defaultLat, defaultLng], 12);
		}
		hint.textContent = areaHint();
	});

	map.on('click', (event) => {
		setPoint(event.latlng.lat, event.latlng.lng, { recenter: true });
	});

	if (districtInput) {
		districtInput.addEventListener('combobox:select', () => {
			loadArea();
		});
	}
	if (subdistrictInput) {
		subdistrictInput.addEventListener('combobox:select', () => {
			loadArea();
		});
	}

	if (hasSaved) {
		createMarker(savedLat, savedLng);
		hint.textContent = 'Titik: ' + savedLat.toFixed(5) + ', ' + savedLng.toFixed(5);
		clearButton.hidden = false;
	}

	loadArea();
})();
