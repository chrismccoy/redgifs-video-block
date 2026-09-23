/**
 * RedGifs Video Block
 *
 * Registers the `redgifs-video-block/redgifs` editor block which
 * presents the user with an input field and Import button. On success
 * the block replaces itself with a native `core/video` block that
 * references the sideloaded media.
 */
(function () {
  "use strict";

  const { createElement: el, useState, useRef } = wp.element;
  const { __ } = wp.i18n;
  const { registerBlockType, createBlock } = wp.blocks;
  const { useBlockProps } = wp.blockEditor;
  const { dispatch } = wp.data;
  const apiFetch = wp.apiFetch;

  const {
    TextControl,
    Button,
    Placeholder,
    Notice,
    Spinner,
    Flex,
    FlexBlock,
  } = wp.components;

  /**
   * SVG icon element displayed in the block inserter
   */
  const BLOCK_ICON = el(
    "svg",
    {
      xmlns: "http://www.w3.org/2000/svg",
      viewBox: "0 0 24 24",
      width: 24,
      height: 24,
    },
    el("path", {
      d: "M4 4h16v12H4V4zm2 2v8h12V6H6zm-2 12h16v2H4v-2z",
    })
  );

  /**
   * Sends the user's URL or bare video ID to the REST endpoint,
   * then replaces the current block with a `core/video` block on
   * success.
   */
  function doImport(input, clientId, ref, setError, setLoading) {
    if (ref.current) {
      return;
    }

    ref.current = true;
    setError("");
    setLoading(true);

    apiFetch({
      path: "/redgifs-video-block/v1/import",
      method: "POST",
      data: { url: input },
    })
      .then(function (data) {
        const attrs = { src: data.video_url };

        if (data.poster_url) {
          attrs.poster = data.poster_url;
        }

        if (data.video_id) {
          attrs.id = data.video_id;
        }

        const videoBlock = createBlock("core/video", attrs);

        dispatch("core/block-editor").replaceBlock(
          clientId,
          videoBlock
        );
      })
      .catch(function (err) {
        const message =
          (err && err.message) ||
          __("An unexpected error occurred.", "redgifs-video-block");

        setError(message);
        setLoading(false);
        ref.current = false;
      });
  }

  registerBlockType("redgifs-video-block/redgifs", {
    title: __("Import RedGifs", "redgifs-video-block"),
    description: __(
      "Import a RedGifs video and insert it as a video block.",
      "redgifs-video-block"
    ),
    icon: BLOCK_ICON,
    category: "media",
    supports: {
      html: false,
      multiple: true,
      reusable: false,
    },

    /**
     * Block editor component.
     *
     * Renders a Placeholder with a URL/ID text input and an Import
     * button. On a successful import the block replaces itself with
     * a `core/video` block whose `src` and `poster` point to the
     * newly sideloaded media.
     */
    edit: function (props) {
      const blockProps = useBlockProps();

      const [url, setUrl] = useState("");
      const [loading, setLoading] = useState(false);
      const [error, setError] = useState("");

      /**
       * Ref-based guard that prevents duplicate concurrent requests.
       */
      const importingRef = useRef(false);

      /**
       * Validates input and sends to the shared `doImport` function.
       */
      function onImport() {
        const input = url.trim();

        if (!input) {
          setError(
            __(
              "Please enter a RedGifs URL or video ID.",
              "redgifs-video-block"
            )
          );
          return;
        }

        doImport(
          input,
          props.clientId,
          importingRef,
          setError,
          setLoading
        );
      }

      /**
       * Triggers an import when the Enter key is pressed inside the text input.
       */
      function onKeyDown(e) {
        if (e.key === "Enter") {
          onImport();
        }
      }

      const children = [];

      if (error) {
        children.push(
          el(
            Notice,
            {
              key: "error",
              status: "error",
              isDismissible: true,
              onRemove: function () {
                setError("");
              },
            },
            error
          )
        );
      }

      children.push(
        el(
          Flex,
          {
            key: "controls",
            align: "flex-end",
            gap: 2,
          },
          el(
            FlexBlock,
            {},
            el(TextControl, {
              label: __(
                "RedGifs URL or Video ID",
                "redgifs-video-block"
              ),
              placeholder: __(
                "e.g. redgifs.com/watch/yourid or just yourid",
                "redgifs-video-block"
              ),
              value: url,
              onChange: setUrl,
              onKeyDown: onKeyDown,
              disabled: loading,
              __nextHasNoMarginBottom: true,
            })
          ),
          el(
            Button,
            {
              variant: "primary",
              onClick: onImport,
              disabled: loading,
              isBusy: loading,
            },
            loading ? el(Spinner, { key: "spinner" }) : null,
            loading
              ? __("Importing…", "redgifs-video-block")
              : __("Import", "redgifs-video-block")
          )
        )
      );

      return el(
        "div",
        blockProps,
        el(
          Placeholder,
          {
            icon: BLOCK_ICON,
            label: __(
              "Import RedGifs Video",
              "redgifs-video-block"
            ),
            instructions: __(
              "Enter a RedGifs URL or video ID to import the video into your media library and insert it as a video block.",
              "redgifs-video-block"
            ),
          },
          children
        )
      );
    },

    /**
     * Save callback.
     */
    save: function () {
      return null;
    },
  });
})();
