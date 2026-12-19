(function () {
    'use strict';

    const panel = document.querySelector('[data-fm-webgpu-panel]');
    const canvas = document.getElementById('fm-webgpu-canvas');
    if (!panel || !canvas || !navigator.gpu) {
        return;
    }

    const controls = panel.querySelector('[data-fm-webgpu-controls]');
    const status = panel.querySelector('[data-fm-webgpu-status]');
    const summary = document.getElementById('fm-webgpu-summary');
    const insight = document.getElementById('fm-webgpu-insight');

    let device;
    let context;
    let pipeline;
    let nodeBuffer;
    let uniformBuffer;
    let bindGroup;
    let format;
    let nodes = [];
    let data = null;
    let selectedDatabase = 'themisdb';
    let selectedNode = -1;
    let animationFrame = 0;
    let resizeObserver;

    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

    const shader = `
        struct Uniforms {
            resolution: vec2<f32>,
            time: f32,
            padding: f32,
        };
        struct Node {
            position: vec2<f32>,
            size: f32,
            strength: f32,
        };
        struct VertexOutput {
            @builtin(position) position: vec4<f32>,
            @location(0) uv: vec2<f32>,
            @location(1) strength: f32,
        };
        @group(0) @binding(0) var<uniform> uniforms: Uniforms;
        @group(0) @binding(1) var<storage, read> nodes: array<Node>;

        @vertex
        fn vs_main(
            @builtin(vertex_index) vertex_index: u32,
            @builtin(instance_index) instance_index: u32
        ) -> VertexOutput {
            let corners = array<vec2<f32>, 6>(
                vec2<f32>(-1.0, -1.0),
                vec2<f32>( 1.0, -1.0),
                vec2<f32>(-1.0,  1.0),
                vec2<f32>(-1.0,  1.0),
                vec2<f32>( 1.0, -1.0),
                vec2<f32>( 1.0,  1.0)
            );
            let node = nodes[instance_index];
            let uv = corners[vertex_index];
            let aspect = max(uniforms.resolution.x / uniforms.resolution.y, 0.1);
            let pulse = 1.0 + 0.06 * sin(uniforms.time * 0.0012 + node.strength * 6.0);
            let offset = uv * node.size * pulse * vec2<f32>(1.0 / aspect, 1.0);
            var output: VertexOutput;
            output.position = vec4<f32>(node.position + offset, 0.0, 1.0);
            output.uv = uv;
            output.strength = node.strength;
            return output;
        }

        @fragment
        fn fs_main(input: VertexOutput) -> @location(0) vec4<f32> {
            let distance = length(input.uv);
            if (distance > 1.0) {
                discard;
            }
            let core = 1.0 - smoothstep(0.25, 1.0, distance);
            let halo = 1.0 - smoothstep(0.7, 1.0, distance);
            let weak = vec3<f32>(0.94, 0.29, 0.22);
            let partial = vec3<f32>(0.98, 0.67, 0.18);
            let full = vec3<f32>(0.12, 0.82, 0.72);
            let low_color = mix(weak, partial, input.strength / 0.35);
            let high_color = mix(partial, full, (input.strength - 0.35) / 0.65);
            let color = select(high_color, low_color, input.strength < 0.35);
            return vec4<f32>(color, (0.42 * halo + 0.58 * core) * input.strength + 0.08);
        }
    `;

    function statusStrength(status) {
        return status === 'full' ? 1 : status === 'limited' ? 0.55 : 0.16;
    }

    function statusLabel(status) {
        if (status === 'full') {
            return 'nativ verfügbar';
        }
        if (status === 'limited') {
            return 'eingeschränkt verfügbar';
        }
        return 'nicht verfügbar';
    }

    function databaseName(key) {
        const info = data && data.database_info && data.database_info[key];
        return info && info.name ? info.name : key;
    }

    function updateNodes() {
        if (!data || !Array.isArray(data.features)) {
            return;
        }
        const count = data.features.length;
        const columns = Math.max(1, Math.ceil(Math.sqrt(count)));
        const rows = Math.max(1, Math.ceil(count / columns));
        nodes = data.features.map(function (feature, index) {
            const column = index % columns;
            const row = Math.floor(index / columns);
            const x = columns === 1 ? 0 : -0.74 + (column / (columns - 1)) * 1.48;
            const y = rows === 1 ? 0 : 0.7 - (row / (rows - 1)) * 1.4;
            const strength = statusStrength(feature[selectedDatabase] || 'no');
            return {
                feature: feature,
                x: x + Math.sin(index * 2.13) * 0.025,
                y: y + Math.cos(index * 1.71) * 0.025,
                strength: strength,
                size: 0.055 + strength * 0.045,
            };
        });
        if (selectedNode >= nodes.length) {
            selectedNode = -1;
        }
        uploadNodes();
        updateSummary();
        requestRender();
    }

    function uploadNodes() {
        if (!device || !nodes.length) {
            return;
        }
        const packed = new Float32Array(nodes.length * 4);
        nodes.forEach(function (node, index) {
            packed[index * 4] = node.x;
            packed[index * 4 + 1] = node.y;
            packed[index * 4 + 2] = node.size;
            packed[index * 4 + 3] = node.strength;
        });
        if (nodeBuffer) {
            nodeBuffer.destroy();
        }
        nodeBuffer = device.createBuffer({
            size: packed.byteLength,
            usage: GPUBufferUsage.STORAGE | GPUBufferUsage.COPY_DST,
        });
        device.queue.writeBuffer(nodeBuffer, 0, packed);
        bindGroup = device.createBindGroup({
            layout: pipeline.getBindGroupLayout(0),
            entries: [
                { binding: 0, resource: { buffer: uniformBuffer } },
                { binding: 1, resource: { buffer: nodeBuffer } },
            ],
        });
    }

    function updateSummary() {
        const full = nodes.filter(function (node) {
            return node.strength === 1;
        }).length;
        const limited = nodes.filter(function (node) {
            return node.strength > 0.2 && node.strength < 1;
        }).length;
        summary.innerHTML =
            '<strong>' + nodes.length + '</strong> Fähigkeiten · ' +
            '<strong>' + full + '</strong> nativ · ' +
            '<strong>' + limited + '</strong> teilweise';
    }

    function updateControls() {
        if (!data || !Array.isArray(data.databases)) {
            return;
        }
        controls.textContent = '';
        if (!data.databases.includes(selectedDatabase)) {
            selectedDatabase = data.databases[0];
        }
        data.databases.forEach(function (database) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'fm-webgpu-database-btn';
            button.textContent = databaseName(database);
            button.setAttribute('aria-pressed', String(database === selectedDatabase));
            button.addEventListener('click', function () {
                selectedDatabase = database;
                selectedNode = -1;
                controls.querySelectorAll('button').forEach(function (candidate) {
                    candidate.setAttribute('aria-pressed', String(candidate === button));
                });
                updateNodes();
            });
            controls.appendChild(button);
        });
    }

    function resize() {
        const ratio = Math.min(window.devicePixelRatio || 1, 2);
        const width = Math.max(1, Math.floor(canvas.clientWidth * ratio));
        const height = Math.max(1, Math.floor(canvas.clientHeight * ratio));
        if (canvas.width !== width || canvas.height !== height) {
            canvas.width = width;
            canvas.height = height;
        }
    }

    function render(timestamp) {
        animationFrame = 0;
        if (!device || !pipeline || !bindGroup || !nodes.length) {
            return;
        }
        resize();
        device.queue.writeBuffer(
            uniformBuffer,
            0,
            new Float32Array([canvas.width, canvas.height, timestamp, 0])
        );
        const encoder = device.createCommandEncoder();
        const pass = encoder.beginRenderPass({
            colorAttachments: [{
                view: context.getCurrentTexture().createView(),
                clearValue: { r: 0, g: 0, b: 0, a: 0 },
                loadOp: 'clear',
                storeOp: 'store',
            }],
        });
        pass.setPipeline(pipeline);
        pass.setBindGroup(0, bindGroup);
        pass.draw(6, nodes.length);
        pass.end();
        device.queue.submit([encoder.finish()]);
        if (!reducedMotion.matches && !document.hidden) {
            requestRender();
        }
    }

    function requestRender() {
        if (!animationFrame) {
            animationFrame = window.requestAnimationFrame(render);
        }
    }

    function selectNode(index) {
        if (!nodes[index]) {
            return;
        }
        if (selectedNode >= 0 && nodes[selectedNode]) {
            nodes[selectedNode].size = 0.055 + nodes[selectedNode].strength * 0.045;
        }
        selectedNode = index;
        nodes[selectedNode].size = 0.085 + nodes[selectedNode].strength * 0.045;
        uploadNodes();
        requestRender();
        const node = nodes[selectedNode];
        const featureStatus = node.feature[selectedDatabase] || 'no';
        insight.innerHTML =
            '<strong>' + escapeHtml(node.feature.name) + '</strong>' +
            '<span>' + escapeHtml(databaseName(selectedDatabase)) + ': ' +
            escapeHtml(statusLabel(featureStatus)) + '. ' +
            escapeHtml(node.feature.description || '') + '</span>';
    }

    function selectAt(clientX, clientY) {
        const rect = canvas.getBoundingClientRect();
        const x = ((clientX - rect.left) / rect.width) * 2 - 1;
        const y = 1 - ((clientY - rect.top) / rect.height) * 2;
        let nearest = null;
        let distance = Infinity;
        nodes.forEach(function (node) {
            const value = Math.hypot(node.x - x, node.y - y);
            if (value < distance) {
                nearest = node;
                distance = value;
            }
        });
        if (!nearest || distance > 0.18) {
            return;
        }
        selectNode(nodes.indexOf(nearest));
    }

    function escapeHtml(value) {
        const element = document.createElement('span');
        element.textContent = String(value);
        return element.innerHTML;
    }

    async function initialize() {
        try {
            const adapter = await navigator.gpu.requestAdapter();
            if (!adapter) {
                return;
            }
            device = await adapter.requestDevice();
            context = canvas.getContext('webgpu');
            format = navigator.gpu.getPreferredCanvasFormat();
            context.configure({ device: device, format: format, alphaMode: 'premultiplied' });
            uniformBuffer = device.createBuffer({
                size: 16,
                usage: GPUBufferUsage.UNIFORM | GPUBufferUsage.COPY_DST,
            });
            const module = device.createShaderModule({ code: shader });
            pipeline = device.createRenderPipeline({
                layout: 'auto',
                vertex: { module: module, entryPoint: 'vs_main' },
                fragment: {
                    module: module,
                    entryPoint: 'fs_main',
                    targets: [{
                        format: format,
                        blend: {
                            color: {
                                srcFactor: 'src-alpha',
                                dstFactor: 'one-minus-src-alpha',
                                operation: 'add',
                            },
                            alpha: {
                                srcFactor: 'one',
                                dstFactor: 'one-minus-src-alpha',
                                operation: 'add',
                            },
                        },
                    }],
                },
                primitive: { topology: 'triangle-list' },
            });
            resizeObserver = new ResizeObserver(function () {
                requestRender();
            });
            resizeObserver.observe(canvas);
            canvas.addEventListener('pointerdown', function (event) {
                selectAt(event.clientX, event.clientY);
            });
            canvas.addEventListener('keydown', function (event) {
                if (!nodes.length) {
                    return;
                }
                if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
                    event.preventDefault();
                    selectNode((selectedNode + 1 + nodes.length) % nodes.length);
                } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
                    event.preventDefault();
                    selectNode(selectedNode < 0 ? nodes.length - 1 : (selectedNode - 1 + nodes.length) % nodes.length);
                } else if (event.key === 'Home') {
                    event.preventDefault();
                    selectNode(0);
                } else if (event.key === 'End') {
                    event.preventDefault();
                    selectNode(nodes.length - 1);
                } else if ((event.key === 'Enter' || event.key === ' ') && selectedNode < 0) {
                    event.preventDefault();
                    selectNode(0);
                }
            });
            panel.hidden = false;
            status.textContent = 'WebGPU-Landschaft aktiv. Die vollständige Tabelle bleibt darunter verfügbar.';
            if (data) {
                updateControls();
                updateNodes();
            }
        } catch (error) {
            status.textContent = 'WebGPU ist hier nicht verfügbar. Die vollständige Vergleichstabelle bleibt aktiv.';
        }
    }

    document.addEventListener('themisdb:feature-data', function (event) {
        data = event.detail;
        selectedDatabase = 'themisdb';
        if (pipeline) {
            updateControls();
            updateNodes();
        }
    });

    document.addEventListener('visibilitychange', function () {
        if (document.hidden && animationFrame) {
            window.cancelAnimationFrame(animationFrame);
            animationFrame = 0;
        } else if (pipeline && !reducedMotion.matches) {
            requestRender();
        }
    });

    initialize();
}());
