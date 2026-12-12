import { forwardRef, useState, type ChangeEvent } from 'react';
import IconButton from '@mui/material/IconButton';
import InputAdornment from '@mui/material/InputAdornment';
import TextField, { type TextFieldProps } from '@mui/material/TextField';
import { technicalTextStyle } from '../../design/direction';
import { Glyph } from './Glyph';

/**
 * Inputs whose behaviour differs from a plain text field.
 *
 * A field with a label, helper text and an error message is already MUI's job
 * and the theme already styles it, so only the three shapes that need their own
 * behaviour are wrapped here. Creating a wrapper for the rest would add a layer
 * that does nothing the theme does not already do.
 *
 * `slotProps` is the v9 way to reach the input element; the old `InputProps`
 * escape hatch is gone, which is why the adornments are attached through the
 * slot API rather than a prop spread.
 */

type BaseProps = Omit<TextFieldProps, 'type' | 'variant'>;

/**
 * Search: a glyph inside the field, and a clear control that only exists while
 * there is something to clear. `type="search"` is kept for the soft keyboard.
 */
export const SearchField = forwardRef<HTMLDivElement, BaseProps>(function SearchField(
  { value, onChange, placeholder = 'جست‌وجو…', slotProps, ...rest },
  ref,
) {
  const hasValue = typeof value === 'string' && value !== '';
  return (
    <TextField
      ref={ref}
      type="search"
      value={value}
      onChange={onChange}
      placeholder={placeholder}
      slotProps={{
        ...slotProps,
        input: {
          startAdornment: (
            <InputAdornment position="start">
              <Glyph name="search" size={18} />
            </InputAdornment>
          ),
          endAdornment: hasValue ? (
            <InputAdornment position="end">
              <IconButton
                size="small"
                aria-label="پاک‌کردن جست‌وجو"
                onClick={() => {
                  // The caller owns the value, so a synthetic change event keeps
                  // a single source of truth instead of a second reset path.
                  onChange?.({ target: { value: '' } } as ChangeEvent<HTMLInputElement>);
                }}
              >
                <Glyph name="close" size={16} />
              </IconButton>
            </InputAdornment>
          ) : null,
        },
      }}
      {...rest}
    />
  );
});

/**
 * A value the machine reads: a path, a command, a URL, a version, an e-mail.
 *
 * The field itself is left-to-right and isolated, because typing a path into a
 * right-to-left box puts the caret and the slashes in the wrong order. The label
 * and the helper text stay Persian.
 */
export const TechnicalField = forwardRef<HTMLDivElement, BaseProps>(function TechnicalField(
  { slotProps, ...rest },
  ref,
) {
  return (
    <TextField
      ref={ref}
      slotProps={{
        ...slotProps,
        htmlInput: {
          dir: 'ltr',
          style: technicalTextStyle,
          spellCheck: false,
          ...(typeof slotProps?.htmlInput === 'object' ? slotProps.htmlInput : {}),
        },
        input: {
          ...(typeof slotProps?.input === 'object' ? slotProps.input : {}),
          sx: { '& input': technicalTextStyle, ...(typeof slotProps?.input === 'object' ? slotProps.input?.sx : {}) },
        },
      }}
      {...rest}
    />
  );
});

/**
 * Password: the text is masked until the reader asks to see it.
 *
 * The toggle is a real control with a state, not a decorative eye: its
 * `aria-pressed` says whether the value is currently visible, and the input's
 * `type` follows it.
 */
export const PasswordField = forwardRef<HTMLDivElement, BaseProps>(function PasswordField(
  { slotProps, ...rest },
  ref,
) {
  const [visible, setVisible] = useState(false);
  return (
    <TextField
      ref={ref}
      type={visible ? 'text' : 'password'}
      slotProps={{
        ...slotProps,
        htmlInput: { dir: 'ltr', autoComplete: 'current-password', ...(typeof slotProps?.htmlInput === 'object' ? slotProps.htmlInput : {}) },
        input: {
          ...(typeof slotProps?.input === 'object' ? slotProps.input : {}),
          endAdornment: (
            <InputAdornment position="end">
              <IconButton
                size="small"
                aria-label={visible ? 'پنهان‌کردن رمز' : 'نمایش رمز'}
                aria-pressed={visible}
                onClick={() => setVisible((current) => !current)}
                edge="end"
              >
                <Glyph name={visible ? 'eyeOff' : 'eye'} size={18} />
              </IconButton>
            </InputAdornment>
          ),
        },
      }}
      {...rest}
    />
  );
});

/**
 * A number the reader types. `inputMode` asks the phone for a numeric keypad,
 * and the spinner is left off because a spin button is the wrong affordance for
 * a quota or a count.
 */
export const NumberField = forwardRef<HTMLDivElement, BaseProps>(function NumberField(
  { slotProps, ...rest },
  ref,
) {
  return (
    <TextField
      ref={ref}
      type="number"
      slotProps={{
        ...slotProps,
        htmlInput: { inputMode: 'numeric', dir: 'ltr', ...(typeof slotProps?.htmlInput === 'object' ? slotProps.htmlInput : {}) },
      }}
      {...rest}
    />
  );
});
